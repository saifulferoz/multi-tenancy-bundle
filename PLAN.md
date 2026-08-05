# Symfony Multi-Tenancy Bundle — Implementation Plan

## 1. Scope & decisions

| Decision | Choice |
| --- | --- |
| Package | `saifulferoz/multi-tenancy-bundle` |
| Namespace | `Feroz\MultiTenancyBundle\` |
| PHP | `>=8.3` — raised from the planned 8.2 during the consolidation pass: the code uses typed class constants, which are 8.3+, so 8.2 would have been a parse error on install |
| Symfony | `^7.4 \|\| ^8.0` — 7.4 is LTS, 8.1 is current stable |
| Doctrine | `doctrine/doctrine-bundle ^3.3`, ORM `^3.3` |
| Isolation | Pluggable — discriminator, multi-database, schema-per-tenant |
| Resolution | Resolver chain, subdomain resolver as default |

**Non-goals for v1:** tenant billing/subscriptions, a tenant admin UI, per-tenant
Messenger transports, tenant-aware full-text search.

## 2. Architecture

Two independent axes. Keep them decoupled — this is the single most important
structural decision in the bundle.

- **Resolution** — "which tenant is this request for?" Produces a `TenantId`.
- **Isolation** — "given a tenant, where does its data live?" Consumes a `TenantId`.

Anything that couples these (e.g. a subdomain resolver that also opens a
connection) makes CLI and message-consumer contexts unworkable, because there is
no `Request` there.

```
Request ─▶ TenantResolverChain ─▶ TenantId ─▶ TenantContext (holds current tenant)
                                                    │
                            ┌───────────────────────┼───────────────────────┐
                            ▼                       ▼                       ▼
                   DiscriminatorStrategy   MultiDatabaseStrategy   SchemaStrategy
                   (Doctrine SQL filter)   (connection switch)     (search_path)
```

### 2.1 Core contracts

```php
namespace Feroz\MultiTenancyBundle\Tenant;

interface TenantInterface {
    public function getId(): string|int;
    public function getIdentifier(): string;   // slug used in subdomain/header
    public function isActive(): bool;
}

interface TenantResolverInterface {
    /** @return TenantInterface|null null = "not my job", try next resolver */
    public function resolve(ResolutionContext $context): ?TenantInterface;
    public static function getDefaultPriority(): int;
}

interface TenantContextInterface {
    public function getTenant(): TenantInterface;      // throws if none
    public function hasTenant(): bool;
    public function runFor(TenantInterface $t, callable $fn): mixed;  // scoped switch
}

interface TenantIsolationStrategyInterface {
    public function activate(TenantInterface $tenant): void;
    public function deactivate(): void;
}
```

`ResolutionContext` wraps *either* a `Request` *or* CLI input — never `Request`
directly. That is what keeps resolvers usable from console commands and
Messenger handlers.

`runFor()` must restore the previous tenant in a `finally` block, including on
exception. Nested calls must work (stack, not a single slot).

### 2.2 Directory layout

As shipped (see §11 for what was planned here but not built):

```
src/
  FerozMultiTenancyBundle.php
  DependencyInjection/
    Configuration.php  FerozMultiTenancyExtension.php  MultiTenancyTags.php
    CompilerPass/TenantFilterPass.php
  Tenant/
    TenantInterface.php  Tenant.php  TenantContext.php
    TenantContextInterface.php  RequestScopedTenantContextInterface.php
    ResolutionContext.php  ResolutionSource.php
    Registry/  (interface + InMemory + Doctrine)
  Resolver/
    TenantResolverChain.php  ExplicitTenantResolver.php
    SubdomainTenantResolver.php  HeaderTenantResolver.php
  Isolation/
    TenantIsolationStrategyInterface.php  NullIsolationStrategy.php
    Discriminator/DiscriminatorIsolationStrategy.php
    Database/  (strategy, TenantSwitchingDriver, middleware, DSN resolver)
  EventListener/TenantRequestListener.php
  Command/
    TenantAwareCommand.php  TenantListCommand.php
    TenantEachCommand.php  TenantRunner.php  TenantRunResult.php
  Doctrine/
    Attribute/  (TenantAware, TenantShared)
    Filter/TenantFilter.php  TenantMetadataRegistry.php
    TenantFilterInitializer.php
    EventListener/TenantWriteListener.php
  Security/
    TenantUserProvider.php  TenantPermissionVoter.php
    TenantTokenAssertionListener.php  (+ membership/token interfaces)
    Api/  (ApiTenantAssertionListener, claim extractor, HeaderPolicy)
  Exception/
tests/  (Unit/ Security/)
```

Two structural differences from the plan above: services are registered in PHP
in the extension rather than a `config/services.php`, and tests are split
`Unit/` + `Security/` rather than `Unit/` + `Functional/` — the security suite
*is* the functional suite, and naming it so keeps its purpose visible.

## 3. Isolation strategies

### 3.1 Discriminator (build first)

Doctrine SQL filter injects `AND t.tenant_id = :tenant` into every query against
entities marked `#[TenantAware]`.

Build this one first — not because it is the simplest, but because it is where
the security bugs live, and everything downstream benefits from the tests.

Known sharp edges, each needs a test (all verified against ORM 3.5 — see
[PHASE-2-3-CONTRACTS.md](PHASE-2-3-CONTRACTS.md) §0):
- **Filters do not apply to `EntityManager::find()` on an identity-map hit.**
  Confirmed by probe: a previously loaded entity of another tenant is returned
  with no SQL issued, so no filter runs. Mitigation: `clear()` on switch, owned by
  `runFor()` — this is a security control, not an optimisation.
- **Filters do not apply to native SQL or DBAL query builder.** Confirmed.
  Document loudly; mitigate with the schema audit command.
- ~~Filters do not apply to eager-loaded to-one associations.~~ **Not true in
  ORM 3** — verified that the eager path does apply filters. Claim removed.
- **`tenant_id` on insert *and update*** — a listener assigns it from context on
  `prePersist` and rejects any flush (insert or update) carrying a different
  tenant id.
- **Unique constraints** must become composite `(tenant_id, slug)`, not `(slug)`.

### 3.2 Multi-database

A `TenantConnectionFactory` produces a DBAL connection per tenant from a DSN
template (`mysql://…/tenant_%identifier%`) or from per-tenant credentials in the
registry.

Verified against DBAL 4.4.4 — see [PHASE-4-CONTRACTS.md](PHASE-4-CONTRACTS.md):
- Wrap the default connection in a proxy whose underlying connection is swapped
  on `activate()`. Do **not** rebuild the EntityManager per request — expensive
  and it breaks any service holding an EM reference.
- Connection **pool** with an LRU cap (default 5), not one repointed connection:
  probe measured repointing at **74× the cost** of pooling, on local SQLite —
  a network DB is worse. The cap also stops a 500-tenant worker exhausting
  `max_connections`.
- `EntityManager::clear()` on every switch. **Swapping the connection alone does
  not isolate anything** — probe showed a correct swap still served tenant A's
  row *and* flushed a tenant-A entity into tenant B's database. Ids collide
  across tenant DBs, so the identity map answers before SQL is ever issued.
- `close()` mid-transaction **silently discards the write** (no exception,
  nesting reset to 0). `activate()`/`deactivate()` must refuse to switch while a
  transaction is active.

### 3.3 Schema-per-tenant (build last)

PostgreSQL only. `activate()` issues `SET search_path TO tenant_x, public`.

- Must re-issue `search_path` on reconnect — pooled/reconnected connections
  silently revert to the default and queries then hit the *wrong* schema. This is
  the failure mode that makes this strategy risky; gate it behind a
  connection-level event listener, not a one-shot call.
- Guard the platform at compile time: throw from the extension if this strategy
  is enabled and the configured platform isn't Postgres.

## 4. Resolution

`TenantResolverChain` iterates tagged resolvers by priority; first non-null wins.

As shipped:

| Resolver | Priority | Notes |
| --- | --- | --- |
| `ExplicitTenantResolver` | 300 | console `--tenant`, Messenger stamps, tests |
| `HeaderTenantResolver` | 200 | `X-Tenant-Id`; off by default — **must** be stripped at the edge proxy or any client can spoof a tenant |
| `SubdomainTenantResolver` | 100 | default; requires `base_domain` for suffix stripping |

`ExplicitTenantResolver` replaced the planned `EnvironmentTenantResolver`, which
would have read `TENANT_ID` from the environment — a narrower version of the same
idea, and easier to leave dangerously set across a process.
`PathPrefixTenantResolver` (`/t/{slug}`) was not built; a custom resolver tagged
`multi_tenancy.resolver` covers it.

Security notes to carry into implementation:
- The header resolver is a privilege-escalation vector if the app trusts a
  client-supplied header. Ship it **disabled by default**, and document that it
  requires `trusted_proxies` plus edge stripping.
- Unresolved tenant → configurable: `throw` (default), `null_tenant`, or
  `redirect`. Never silently fall through to an unfiltered EM; that is a
  cross-tenant data leak.
- Exclude paths (`/_wdt`, `/health`) from resolution via config.

## 5. Per-tenant authentication & authorization

Full contracts in [PHASE-5-AUTH-CONTRACTS.md](PHASE-5-AUTH-CONTRACTS.md).
Verified against symfony/security 8.1.

- **Symfony tokens carry no tenant.** Probe: a serialized token holds the user
  identifier, roles, and firewall name — nothing else. With a shared session
  cookie across subdomains, a session from tenant A replays intact at tenant B.
  Combined with a provider that reloads by identifier alone, **a user
  authenticated in one tenant is authenticated in all of them.**
- Two independent defences, both shipped, each tested with the other disabled:
  bind the tenant into the token, and re-verify membership in `refreshUser()`.
- **`refreshUser()` must throw `UserNotFoundException`** to reject — that is the
  framework's own deauthentication path (`ContextListener.php:209–268`). A custom
  exception escapes as a 500.
- **Fail closed:** no tenant resolved → deny. Treating it as "skip the check"
  turns every non-tenant route into an auth bypass.
- **Listener ordering is forced:** tenant resolution at priority 24, between
  `RouterListener` (32) and the firewall (8). Resolve later and `refreshUser`
  runs with no tenant context.
- **Per-tenant roles cannot use `role_hierarchy`** — it compiles into the
  container, one per app. Authorization goes through a voter reading tenant data
  at runtime; app code checks *permissions*, never role names.
- Identity model (`scoped` | `shared`) is a **compile-time** choice; the
  container wires exactly one provider. Two live auth paths in one deployment is
  the wrong kind of flexibility.

## 6. API (stateless) requests

Full contracts in [PHASE-6-API-CONTRACTS.md](PHASE-6-API-CONTRACTS.md).
"Tenant-wise response" = authenticate and authorize the API caller correctly per
tenant; the response *schema* is identical for all tenants.

- **The tenant comes from the verified token claim**, never a client header. If
  the request also resolves a tenant and the two disagree → **403**, logged
  critical. Never silently prefer one.
- **`AccessTokenHandlerInterface` receives only the token string** — no
  `Request`, no host. It structurally cannot compare token-tenant against
  URL-tenant, so the comparison lives in a listener at priority 4, after the
  firewall.
- **Correction to §5:** on a `stateless: true` firewall Symfony does not register
  the `ContextListener` at all, so `refreshUser()` never runs and Phase 5's
  second defence **does not exist on the API path**. The API's second defence is
  the permission voter's subject-ownership check.
- **Scopes intersect permissions, never replace them.** A token cannot grant more
  than its user has.
- **Revocation must not wait for token expiry** — support a revocation list keyed
  by `(user, tenant)`.
- **Errors must not leak tenant existence.** Probing a foreign tenant returns 403
  whether or not it exists, or the API becomes an enumeration oracle.
- **Serialization-time leak guard** as a last line of defence: a normalizer
  asserts every serialized tenant-owned entity belongs to the active tenant.
  Deliberately redundant with Phases 3–4; turns a silent breach into a 500.

## 7. Beyond the request cycle

These are what separate a real bundle from a demo, and they are where most
homegrown implementations break.

- **Console** — ✅ shipped. `tenant:each <command>` fans any command across
  tenants; `tenant:list` shows the registry. No default selection, unknown
  identifiers abort before any work, and one failing tenant does not abandon the
  rest. Migrations are one use of `tenant:each` rather than a separate command.
- **Messenger** — ❌ **not implemented.** `TenantStamp` on dispatch plus
  middleware re-activating the tenant on the consumer side. Without it, async
  handlers run under whatever tenant the worker last touched. This is the
  largest remaining correctness gap: an application using Messenger today gets
  no tenant scoping in its handlers.
- **Cache/session isolation** — ❌ **not implemented.** Cache keys are not
  prefixed with the tenant id, so a shared Redis leaks across tenants. Note the
  session half is partly addressed: `TenantTokenAssertionListener` rejects a
  replayed cross-tenant session even when the cookie is shared.
- **Migrations** — ✅ shipped via `tenant:each`, with the per-tenant result
  collection and `--dry-run` described above.

## 8. Phasing

Each phase ends green and useful on its own.

| Phase | Deliverable | State |
| --- | --- | --- |
| 1 | Skeleton: composer.json, bundle class, DI extension, config tree | ✅ `d25dce7`, `e1b625a` |
| 2 | Contracts + `TenantContext` + registry + resolver chain + subdomain resolver | ✅ `d25dce7`, `4117a49` |
| 3 | Discriminator strategy + filter + write listener + **security tests** | ✅ `bb342ac` |
| 4 | Multi-database strategy + driver-level pool + `tenant:each` | ✅ `35c39aa`, `673601f` |
| 5a | **Tenant-bound tokens + `TenantUserProvider` + membership** | ✅ `50695c9` |
| 5b | **Per-tenant RBAC: permission voter** | ✅ `50695c9` |
| 6a | **API: token-claim resolution + mismatch listener** | ✅ `50695c9` |
| 6b | Serialization leak guard, tenant-safe pagination, cross-tenant tokens | ❌ not built |
| 5c | Per-tenant SSO (OIDC/SAML) behind an adapter | ❌ not built |
| 7 | Messenger + cache prefixing (console shipped in phase 4) | ❌ not built |
| 8 | Schema-per-tenant (Postgres) | ❌ not built |
| 9 | CI matrix, docs, `1.0.0` | ❌ not built |

**5a and 6a could not be deferred** — without them the bundle would ship a
cross-tenant account takeover (§5) and a confused-deputy API (§6) by default.
6a depends on 5b: the API's second defence *is* the voter, because `refreshUser`
does not run on stateless firewalls.

Two items shifted during implementation. `tenant:migrate` became the generic
`tenant:each`, which moved console work from phase 7 into phase 4. And 5b lost
its "catalogue, cache" scope: permission caching is unbuilt, and the permission
catalogue was written then removed as dead code when the lint command it existed
for was not built.

## 8.1 Outstanding work, by risk

Ranked by what a user would actually hit:

1. **Messenger tenant propagation** (phase 7) — async handlers currently run
   under whatever tenant the worker last touched. Silent, and a correctness bug
   rather than a missing feature.
2. **Cache key prefixing** (phase 7) — a shared Redis leaks across tenants.
3. **`tenant:schema:audit`** (Phase 2–3 §4.4) — catches `UNIQUE(slug)` that
   should be `UNIQUE(tenant_id, slug)`, which surfaces only when two tenants pick
   the same slug.
4. **Heterogeneous platform detection** (Phase 4 §5) — MySQL and PostgreSQL
   tenants on one connection generate wrong SQL with no error.
5. Serialization leak guard, SSO, schema-per-tenant — additive, not gaps.

**Resolved:** the CI matrix now runs PHP 8.3/8.4/8.5 x Symfony 7.4/8.0 plus a
lowest-dependency lane, so the `composer.json` support range is verified rather
than claimed.

## 8.2 Where the design was wrong

Consolidation pass, after phases 1–6 shipped. Recorded because the pattern is
the point: every one of these was caught by building or testing, not by review.

| # | The plan said | Reality |
| --- | --- | --- |
| 1 | Eager to-one associations bypass Doctrine filters | **False in ORM 3.** Filters *are* applied on that path. ORM 2.x folklore |
| 2 | Pool DBAL `Connection` objects per tenant | **Impossible.** DBAL owns the `DriverConnection` lifecycle and reconnects after every `close()`. Pool lives inside a `Driver` wrapper. Class + 12 tests deleted |
| 3 | Unwrap a pooled `Connection` to a `DriverConnection` | `getNativeConnection()` returns raw PDO, not a DBAL type. Would have failed at runtime |
| 4 | Swap the connection to isolate multi-database tenants | Necessary but **not sufficient**: the identity map still served the other tenant's row, and flushing wrote into the wrong database |
| 5 | Filter returns `''` when unconfigured | Fail-open. `FilterCollection::disable()` discards the instance, so it silently reverted to unconfigured mid-run and returned every tenant's rows. Now throws |
| 6 | `TenantContext` needs only `runFor()` | A request spans two events and cannot be a callback. Needed `enter()`/`leave()`. Found by PHPStan, not design |
| 7 | Decorate the DBAL driver through DI | DoctrineBundle builds it from a class name, not a service. Middleware is the only seam |
| 8 | `>=8.2` | Typed class constants are 8.3+. Install on 8.2 would parse-error |
| 9 | `TenantMigrateCommand` + `TenantCreateCommand` | One generic `tenant:each`, so `doctrine/migrations` stays optional |

Items 1–5 are the substantive ones, and four of the five are cases where the
plan would have shipped something that *looked* correct: a filter that filters
nothing, a pool that pools nothing, a connection swap that leaks anyway. That is
the argument for the probe-then-build sequence and for mutation-testing each
security control rather than trusting a green suite.

## 9. Testing

- **Unit** — resolvers, chain priority, context stack incl. exception unwinding.
- **Functional** — boot a real kernel with a SQLite (discriminator) and a
  Postgres/MySQL (multi-db) test app under `tests/Functional/app/`.
- **The security suite is the point of the project.** Explicitly assert:
  - tenant A cannot read tenant B's rows via repository, DQL, or lazy relation
  - identity map does not leak across a `runFor()` switch (Phase 3 probe)
  - a correct connection swap without `clear()` still leaks, and `runFor()`
    prevents it — read *and* write side (Phase 4 probe)
  - a flush carrying a foreign `tenant_id` is rejected
  - an unresolved tenant never yields unfiltered results
  - a session token from tenant A is rejected at tenant B (Phase 5 probe), with
    each of the two defences tested in isolation
  - permissions never cross tenants; a subject from another tenant is denied
- CI matrix: PHP 8.3/8.4/8.5 × Symfony 7.4/8.0, plus a `--prefer-lowest` lane on
  the oldest supported PHP. The lowest lane is the one that earns its keep: it
  caught `Configuration::enableNativeLazyObjects()` being absent from ORM 3.0,
  which `^3.0` allows.
  The cross-tenant auth suite runs against **both** identity models.
- PHPStan level 8 (level 9 on `src/Tenant` and `src/Security`), PHP-CS-Fixer,
  Rector.

## 10. Risks

| Risk | Mitigation |
| --- | --- |
| Doctrine filter bypasses (to-one eager loads, native SQL) | Documented limits + dedicated failing-case tests; consider a `TenantAware` repository base class |
| Identity map leakage on switch | Force `clear()` in `runFor()`; test it |
| Connection exhaustion (multi-db) | LRU pool cap, default 5 |
| Postgres `search_path` reset on reconnect | Connection-event listener, not one-shot; Postgres-only guard |
| Spoofed `X-Tenant-Id` | Disabled by default; docs require edge stripping |
| **Cross-tenant session replay** | Tenant-bound tokens **+** `refreshUser` membership check; per-tenant session cookie by default |
| SSO assertion from the wrong tenant's IdP | Validate `iss` against tenant config; bind `state`/`nonce` to tenant |
| Two live auth code paths (`scoped`/`shared`) | Compile-time choice, container wires exactly one; both covered in CI |
| Custom permissions defeat static checking | `tenant:permissions:lint` reports uncatalogued attributes |
| **API confused deputy** (tenant-A token at tenant-B host) | Token claim authoritative + mismatch listener at priority 4 → 403 |
| `refreshUser` defence absent on stateless firewalls | Voter-level subject-ownership check is the API's second defence; regression test asserts the gap |
| Tenant enumeration via API error codes | Uniform 403 for foreign tenants regardless of existence |
| Stale JWT keeps access after membership revoked | Revocation list keyed by `(user, tenant)`; no reliance on expiry |
| Scope creep from 3 strategies | Strict phasing; 6 is droppable |

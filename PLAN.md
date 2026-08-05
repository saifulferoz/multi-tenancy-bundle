# Symfony Multi-Tenancy Bundle — Implementation Plan

## 1. Scope & decisions

| Decision | Choice |
| --- | --- |
| Package | `saifulferoz/multi-tenancy-bundle` |
| Namespace | `Feroz\MultiTenancyBundle\` |
| PHP | `>=8.2` (local is 8.5; 8.2 is the oldest with active security support) |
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

```
src/
  FerozMultiTenancyBundle.php
  DependencyInjection/
    Configuration.php
    FerozMultiTenancyExtension.php
    CompilerPass/TenantResolverPass.php        # collects tagged resolvers
  Tenant/
    TenantInterface.php  TenantContext.php  ResolutionContext.php
    Registry/TenantRegistryInterface.php       # doctrine + in-memory impls
  Resolver/
    TenantResolverChain.php
    SubdomainTenantResolver.php  HeaderTenantResolver.php
    PathPrefixTenantResolver.php  EnvironmentTenantResolver.php   # CLI
  Isolation/
    Discriminator/  Database/  Schema/
  EventListener/
    TenantRequestListener.php  TenantExceptionListener.php
  Messenger/
    TenantStamp.php  TenantMiddleware.php
  Command/
    TenantListCommand.php  TenantMigrateCommand.php  TenantCreateCommand.php
  Doctrine/
    TenantFilter.php  TenantAwareInterface.php
    EventListener/TenantIdAssignmentListener.php
config/services.php
tests/  (Unit/ Functional/)
```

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

| Resolver | Priority | Notes |
| --- | --- | --- |
| `EnvironmentTenantResolver` | 300 | `TENANT_ID` env — CLI/worker escape hatch |
| `HeaderTenantResolver` | 200 | `X-Tenant-Id`; **must** be stripped at the edge proxy or any client can spoof a tenant |
| `SubdomainTenantResolver` | 100 | default; needs `tenant_domain` config for suffix stripping |
| `PathPrefixTenantResolver` | 50 | `/t/{slug}/…` |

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

- **Messenger** — `TenantStamp` added on dispatch, middleware re-activates the
  tenant on the consumer side. Without this, async handlers run under whatever
  tenant the worker last touched.
- **Console** — a global `--tenant` option, plus `tenant:each <command>` to fan a
  command across all tenants. Commands must fail loudly when a tenant-aware
  command is run with no tenant resolved.
- **Cache/session isolation** — prefix cache keys with the tenant id. A shared
  Redis with unprefixed keys leaks data across tenants and is easy to miss.
- **Migrations** — `tenant:migrate` loops tenants for the DB/schema strategies.
  Needs `--dry-run` and must report per-tenant success/failure without aborting
  the whole run on the first failure.

## 8. Phasing

Each phase ends green and useful on its own.

| Phase | Deliverable |
| --- | --- |
| 1 | Skeleton: composer.json, bundle class, DI extension, config tree, CI |
| 2 | Contracts + `TenantContext` + registry + resolver chain + subdomain resolver |
| 3 | Discriminator strategy + filter + id-assignment listener + **security tests** |
| 4 | Multi-database strategy + connection pool + `tenant:migrate` |
| 5a | **Tenant-bound tokens + `TenantUserProvider` + membership** (local auth) |
| 5b | **Per-tenant RBAC: permission voter, catalogue, cache** |
| 6a | **API: token-claim resolution + mismatch listener + problem+json errors** |
| 6b | Serialization leak guard, tenant-safe pagination, cross-tenant tokens |
| 5c | Per-tenant SSO (OIDC/SAML) behind an adapter |
| 7 | Messenger, console integration, cache prefixing |
| 8 | Schema-per-tenant (Postgres) |
| 9 | Docs, upgrade notes, `1.0.0` |

Phases 3–6 are the bulk of the work. **5a and 6a cannot be deferred** — without
them the bundle ships a cross-tenant account takeover (§5) and a confused-deputy
API (§6) by default. 6a depends on 5b: the API's second defence *is* the voter,
because `refreshUser` does not run on stateless firewalls.

5c (SSO) is the natural cut line if scope needs trimming — local auth + RBAC +
API is a coherent release. Phase 8 remains genuinely optional.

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
- CI matrix: PHP 8.2/8.3/8.4/8.5 × Symfony 7.4/8.1, plus `--prefer-lowest`.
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

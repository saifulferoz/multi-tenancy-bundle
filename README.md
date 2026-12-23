# Multi-Tenancy Bundle

Multi-tenancy for Symfony with tenant-safe defaults.

Tested on PHP 8.3–8.5 × Symfony 7.4 and 8.x, including a lowest-dependency lane.

Every isolation decision in this bundle was verified against real Doctrine and
Symfony behaviour rather than assumed. The reasoning — including the places the
original design turned out to be wrong — is recorded in:

- [PLAN.md](PLAN.md) — architecture, phasing, **§8.1 outstanding work by risk**,
  and **§8.2 where the design was wrong**
- [CHANGELOG.md](CHANGELOG.md) — what shipped in each release

The sharp edges that drove each decision are documented inline, next to the code
that handles them, and pinned down by `tests/Security/`.

## Status

| Phase | State |
| --- | --- |
| Tenant context, resolvers, registry | done |
| Discriminator isolation + write protection | done |
| DI wiring | done |
| Multi-database isolation | done |
| Per-tenant auth & RBAC | done |
| API (stateless) auth | done |
| Messenger tenant propagation | done |
| Cache key prefixing | done |
| Schema audit command | done |
| Heterogeneous platform detection | done |
| Per-tenant issuer validation (Keycloak realms) | done |

Released versions are listed in the [CHANGELOG](CHANGELOG.md).

**Not yet built** — see [PLAN.md §8.1](PLAN.md): per-tenant SSO (OIDC/SAML),
schema-per-tenant isolation, a serialization leak guard, and an API response
envelope. These are additive features rather than gaps: every known
silent-failure mode is closed and covered by tests.

## Installation

```bash
composer require saifulferoz/multi-tenancy-bundle
```

```php
// config/bundles.php
return [
    Feroz\MultiTenancyBundle\FerozMultiTenancyBundle::class => ['all' => true],
];
```

```yaml
# config/packages/multi_tenancy.yaml — subdomain-per-tenant web app
multi_tenancy:
    preset: web
    registry:
        entity: App\Entity\Tenant
    resolvers:
        subdomain:
            base_domain: app.example.com
```

```yaml
# config/packages/multi_tenancy.yaml — token-authenticated API
multi_tenancy:
    preset: api
    registry:
        entity: App\Entity\Tenant
    security:
        membership_provider: App\Security\MembershipProvider
```

A preset is a starting point, not a lock: **every key it sets can be overridden
by stating it explicitly.** `preset: api` turns off subdomain resolution and
turns on the API tenant assertion, so an API-first application never configures
a base domain for subdomains it does not have.

For the web preset, `base_domain` is required. The tenant label is found by
stripping this suffix; guessing it by counting dots breaks on multi-label
suffixes such as `co.uk` and on staging hosts like
`acme.staging.app.example.com`.

## The tenant entity

```php
use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantShared;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

#[ORM\Entity]
#[TenantShared]                       // required, see below
class Tenant implements TenantInterface
{
    #[ORM\Id, ORM\Column]
    public int $id;

    #[ORM\Column(unique: true)]
    public string $identifier;        // the subdomain label

    #[ORM\Column]
    public bool $active = true;

    public function getId(): string|int { return $this->id; }
    public function getIdentifier(): string { return $this->identifier; }
    public function isActive(): bool { return $this->active; }
}
```

The tenant entity **must** be `#[TenantShared]`. It is looked up before a tenant
is known, so filtering it by tenant would be circular and would resolve nothing.

Lookups are memoised per request, since resolution runs on every request.
`EntityManager::clear()` during a tenant switch detaches those instances — they
stay readable, which is all resolution needs, but **treat them as read-only**:
mutating a detached entity and flushing silently discards the change.

Leave `registry.entity` unset to get an empty in-memory registry (nothing
resolves), or override the `TenantRegistryInterface` alias with your own.

## Marking entities

Every entity must declare its relationship to tenancy. This is enforced at
runtime because silently leaving an entity unfiltered is how tenant leaks ship.

```php
use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantAware;
use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantShared;
use Feroz\MultiTenancyBundle\Doctrine\TenantOwnedTrait;
use Feroz\MultiTenancyBundle\Security\TenantOwnedInterface;

#[ORM\Entity]
#[TenantAware]                                  // scoped to one tenant
class Invoice implements TenantOwnedInterface
{
    use TenantOwnedTrait;                       // column + accessor
}

#[ORM\Entity]
#[TenantShared]                                 // global reference data
class Currency {}
```

`TenantOwnedTrait` supplies the mapped `tenant_id` column and the accessor the
permission voter needs, so tenancy costs one attribute, one interface and one
`use` per entity rather than the same four things written out each time.

**Implement `TenantOwnedInterface` on anything you pass to `isGranted()`.**
Without it the voter cannot tell a tenant-owned subject from a value object, so
its ownership check silently degrades to "permission alone". The trait exists
largely to make that hard to forget.

Bring your own column instead with `#[TenantAware(field: 'ownerId')]` if you
need a different name or a non-integer tenant key.

Marking is inherited, so a subclass cannot escape it. For incremental adoption
on an existing codebase:

```yaml
multi_tenancy:
    unmarked_entities: allow   # treat unmarked entities as shared
```

## Usage

Within a request the tenant is resolved automatically:

```php
public function __construct(private TenantContextInterface $tenants) {}

public function index(): Response
{
    $tenant = $this->tenants->getTenant();   // throws if none resolved
}
```

Outside a request — console commands, message handlers, cross-tenant jobs:

```php
$this->tenants->runFor($tenant, function () {
    // reads and writes are scoped to $tenant here
});
```

Always prefer `runFor()`. It clears the EntityManager on entry and exit and
restores the previous tenant even when the callback throws.

## Why `runFor()` clears the EntityManager

Doctrine's SQL filter applies when SQL is generated. A read answered from the
UnitOfWork identity map issues no SQL, so no filter runs — and the identity map
is keyed by class + id with no notion of a tenant, while row ids collide across
tenants by construction.

Without clearing, this returns another tenant's row:

```php
$em->getFilters()->enable('tenant')->setParameter('tenant_id', 1);
$em->find(Doc::class, 1);                     // tenant 1's row, cached

$em->getFilters()->enable('tenant')->setParameter('tenant_id', 2);
$em->find(Doc::class, 1);                     // still tenant 1's row
```

`clear()` is therefore a security control, not an optimisation, and
`TenantContext` owns it rather than trusting callers. `tests/Security/` pins
this down; the tests were verified by mutation — disabling the clear fails them.

This applies to `strategy: database` too, and the consequence there is worse.
With the connection correctly pointed at another tenant's database, an entity
loaded before the switch is still served from the identity map, and flushing it
writes into the **wrong tenant's database** while leaving the original untouched
— no error, nothing logged. Ids collide across tenant databases by construction,
so this is the normal case rather than an edge case.

## Isolation strategies

### `discriminator` (default)

One database, a `tenant_id` column on every `#[TenantAware]` entity, enforced by
a Doctrine SQL filter on read and by a flush listener on write.

The bundle registers and enables the filter itself, on the default entity
manager. There is nothing to add to `doctrine.yaml`. If you declare a filter of
your own under the same name (`doctrine.filter_name`), yours is used; extend
`AbstractTenantFilter` so that it keeps the rule below.

### Rows shared by every tenant

Some tables hold both kinds of row: templates you publish for everyone, next to
the ones each tenant writes. Name one tenant as the owner of the shared rows:

```yaml
multi_tenancy:
    shared_owner: platform   # identifier of an ordinary tenant in the registry
```

and opt in per entity:

```php
#[ORM\Entity]
#[TenantAware(readShared: true)]
class Template {}
```

| Active tenant | Reads | Writes |
| --- | --- | --- |
| `acme` | its own rows and `platform`'s | its own rows |
| `platform` | its own rows only | its own rows |

- Entities that do not opt in stay private, `platform`'s rows included.
- Leave `shared_owner` empty and `readShared` has no effect. An identifier that
  is not in the registry throws, rather than quietly hiding the shared rows.
- `UNIQUE(tenant_id, slug)` lets a tenant reuse a shared slug, so a lookup by
  slug alone can find two rows. Decide which one wins.
- `TenantPermissionVoter` still refuses a subject owned by another tenant, shared
  rows included. Check a permission to view them without passing the subject.
- `tenant:each` runs for `platform` too, as for any tenant.

### Reads with no active tenant are refused

With either strategy, reading a `#[TenantAware]` entity while no tenant is
active throws `NoTenantResolvedException`. This holds before the first tenant is
set and after a scope ends. Work that spans tenants, such as a report over all
of them, loops over the registry and calls `runFor()` for each one.

`#[TenantShared]` entities are readable at any time.

### `database`

One database per tenant, plus a central one that holds the tenant list.

```yaml
multi_tenancy:
    strategy: database
    database:
        dsn_template: 'mysql://user:pass@host/tenant_%%identifier%%'
        max_connections: 5
    registry:
        entity: App\Entity\Central\Tenant
        entity_manager: central
```

```yaml
# config/packages/doctrine.yaml
doctrine:
    dbal:
        default_connection: app
        connections:
            app: { url: '%env(DATABASE_URL)%' }             # switched per tenant
            central: { url: '%env(CENTRAL_DATABASE_URL)%' }  # never switched
    orm:
        default_entity_manager: app
        entity_managers:
            app:
                connection: app
                mappings:
                    Tenant: { type: attribute, dir: '%kernel.project_dir%/src/Entity/TenantData', prefix: App\Entity\TenantData }
            central:
                connection: central
                mappings:
                    Central: { type: attribute, dir: '%kernel.project_dir%/src/Entity/Central', prefix: App\Entity\Central }
```

**The tenant list needs its own entity manager**, on a connection that is not
switched. Otherwise the list would be read from whichever tenant is active. The
container does not build without it.

**Double the percent signs** in YAML, because Symfony reads `%name%` as a
parameter.

**Entities still need `#[TenantAware]` or `#[TenantShared]`, but no tenant
column.** The database already separates them. If a column is mapped, it is
filled in and checked as in the other strategy.

The `%identifier%` placeholder is required — without it every tenant would
resolve to the same database, which is silent cross-tenant access rather than an
obvious failure. Identifiers are re-validated before substitution, because they
reach a DSN and, during provisioning, `CREATE DATABASE`.

Connections are pooled per tenant and bounded by `max_connections`, so a worker
iterating hundreds of tenants cannot exhaust the server's connection limit.
Pooling lives inside a DBAL driver wrapper: DBAL calls `connect()` again after
every `close()`, so a pool wrapped around the `Connection` would hold nothing.

**Switching is refused while a transaction is open.** DBAL's `close()` discards
an in-flight transaction and resets the nesting level without raising anything,
so the writes would vanish silently. If a scope ends with a transaction still
open, the tenant's database is left anyway, the transaction is rolled back, and
`ActiveTransactionException` says so.

**An unreachable tenant database is an error**
(`TenantDatabaseUnreachableException`), never a fallback to the default one.

**All tenants must be on one database platform.** DBAL caches the platform on
first use and never re-derives it, so a tenant on a different engine would get
SQL built for the first one's platform — silently, since SQLite accepts MySQL's
backtick quoting. A mismatched tenant is rejected rather than served.

Note that swapping the database does **not** isolate on its own — see below.

## Per-tenant authentication and authorization

Optional, and off by default. Requires `symfony/security-bundle`.

```yaml
multi_tenancy:
    security:
        enabled: true
        membership_provider: App\Security\MembershipProvider
        api:
            enabled: true          # for token-authenticated requests
```

### Why a Symfony session alone is not enough

A Symfony token stores the user identifier, roles and firewall name — and
**nothing identifying a tenant**. With a session cookie shared across subdomains,
a session established on `acme.app.example.com` deserializes intact on
`globex.app.example.com`. Pair that with a user provider that reloads by
identifier alone, which is the obvious implementation, and a user authenticated
in *any* tenant is authenticated in *every* tenant.

Two independent defences close this, and each is tested with the other disabled:

1. **Token binding** — `TenantTokenAssertionListener` rejects a token whose
   tenant differs from the active one, and invalidates the session.
2. **Membership re-verification** — `TenantUserProvider` reloads a user only if
   they hold an active membership in the active tenant.

Defence 2 signals rejection with `UserNotFoundException` because that is
Symfony's own deauthentication path; any other exception escapes as a 500.

**Defence 2 does not exist on stateless firewalls.** Symfony only registers
`ContextListener` — and therefore `refreshUser()` — when `stateless: false`, so
API requests rely on defence 1 and the voter instead.

### What you have to implement

Authorization derives entirely from the membership, never from the user row: a
role granted on the user would apply in every tenant at once. So there is no
default — you supply the lookup.

```php
use Feroz\MultiTenancyBundle\Security\TenantMembershipInterface;
use Feroz\MultiTenancyBundle\Security\TenantMembershipProviderInterface;

final class MembershipProvider implements TenantMembershipProviderInterface
{
    public function findMembership(
        string $userIdentifier,
        TenantInterface $tenant,
    ): ?TenantMembershipInterface {
        // null means "not a member here", which reads as "not authenticated
        // here" — that is the intended meaning, not an error.
        return $this->repository->findOneBy([
            'user' => $userIdentifier,
            'tenant' => $tenant->getId(),
        ]);
    }
}
```

A membership answers five questions:

```php
interface TenantMembershipInterface
{
    public function getUserIdentifier(): string;
    public function getTenantId(): string|int;

    /** @return list<string> tenant-local role names */
    public function getRoles(): array;

    /** @return list<string> effective permissions, already flattened */
    public function getPermissions(): array;

    public function isActive(): bool;
}
```

`getPermissions()` returns the flattened set, not roles to expand. The bundle
does not know how a tenant maps roles to permissions — that mapping is yours,
and keeping it out of the interface is what lets "Editor" mean different things
in different tenants.

There is no permission cache: the provider is consulted on each `isGranted()`,
so revoking a membership takes effect on the next request rather than when a
token expires. If that lookup is hot, cache it in your provider — and key the
cache by tenant.

### Authorization

Application code checks **permissions**, never role names:

```php
$this->denyAccessUnlessGranted('post.publish', $post);   // yes
$this->denyAccessUnlessGranted('ROLE_EDITOR');           // no
```

A tenant defines what "Editor" means, so checking `ROLE_EDITOR` hard-codes one
tenant's vocabulary. Symfony's `role_hierarchy` cannot express per-tenant roles
either — it compiles into the container, one hierarchy per application.

Passing the subject matters. `TenantPermissionVoter` denies a permission that is
genuinely held when the subject belongs to another tenant, which is the IDOR the
Doctrine filter does not always catch.

That check only runs on subjects that can answer which tenant owns them:

```php
use Feroz\MultiTenancyBundle\Security\TenantOwnedInterface;

#[ORM\Entity]
#[TenantAware]
class Post implements TenantOwnedInterface
{
    #[ORM\Column(name: 'tenant_id')]
    public ?int $tenantId = null;

    public function getTenantId(): string|int|null
    {
        return $this->tenantId;
    }
}
```

**Without the interface the ownership check silently does nothing** — the voter
falls back to "permission alone", because it cannot tell a tenant-owned subject
from a value object or a plain string. Implement it on anything you pass as a
subject. A `null` owner is treated as *not* belonging to the active tenant
rather than belonging to everyone.

Permission strings are opaque to the bundle, so a typo denies access rather than
erroring. That direction is the safe one, but nothing surfaces the mistake —
there is no permission catalogue or lint command.

### API requests

The tenant comes from the **verified token claim**, never a client header.

`AccessTokenHandlerInterface::getUserBadgeFrom()` receives only the raw token
string — no `Request`, no host — so it cannot compare the token's tenant against
the URL's, and Symfony compares nothing either. Without
`ApiTenantAssertionListener`, a token issued for one tenant and presented at
another tenant's host is served as that other tenant.

A tenant header is advisory. Under the default `require_match` policy, a header
disagreeing with the claim is a **403** rather than being silently resolved in
favour of either side. Rejections name no tenant, so the endpoint cannot be used
to enumerate tenants.

### One identity-provider realm per tenant

If each tenant has its own Keycloak realm (or equivalent), **the tenant claim
inside a token is not sufficient on its own.** Any realm your application trusts
can mint a token carrying any claim value, so a token signed by tenant B's realm
and claiming `tenant: acme` is correctly signed and passes the claim check. Only
the issuer distinguishes them.

```yaml
multi_tenancy:
    security:
        api:
            issuer:
                enabled: true
```

Then let the tenant entity carry its realm:

```php
use Feroz\MultiTenancyBundle\Security\Api\TenantIssuerAware;

class Tenant implements TenantInterface, TenantIssuerAware
{
    #[ORM\Column(nullable: true)]
    public ?string $issuer = null;   // https://kc.example.com/realms/acme

    public function getIssuer(): ?string { return $this->issuer; }
}
```

`TenantIssuerAssertionListener` runs at priority 5 — after the firewall, and
*before* the claim assertion at 4 — so a token from the wrong provider is
rejected before its claims are trusted for anything.

Three behaviours worth knowing:

- **A tenant expecting an issuer rejects a token that has none.** Accepting it
  would make the check skippable by omitting the claim, which is exactly the
  token an attacker would craft.
- **The comparison is exact**, not a prefix — `…/realms/acme-evil` starts with
  `…/realms/acme`.
- **A tenant with no configured issuer is not enforced**, so tenants on a shared
  realm still work; the claim check continues to apply to them.

The issuer is read from the verified claims your authenticator left on the
token — `claims`, `payload`, `jwt_payload` or `token_payload`, or the `iss`
attribute directly. The bundle never parses the raw JWT itself: an unverified
payload is attacker-controlled, and checking it would look like a control while
being none. Point `issuer.provider` at your own service if the tenant-to-issuer
mapping lives outside the entity.

## Cache

Optional, off by default. Requires `symfony/cache`.

```yaml
multi_tenancy:
    cache:
        enabled: true
        pools:
            - app.cache.stats
            - app.cache.reports
```

Named pools are decorated so every key is namespaced by the active tenant. A
shared backend with unprefixed keys is a leak no Doctrine filter catches — the
ORM never sees the read, so two tenants caching `dashboard.stats` get each
other's numbers.

**Pools are named explicitly rather than decorated wholesale.** Symfony's system
caches (router, validator, container metadata) are written before any tenant is
resolved and are global by design; namespacing them per tenant would break boot.
Entries cached with no tenant active go under a separate `shared` namespace.

The decorated pool keeps the interfaces of the original, so autowiring
`CacheInterface` or `TagAwareCacheInterface` still works.

Three things worth knowing:

- **Tags are shared between tenants.** Invalidating a tag drops the entries that
  carry it for every tenant. Nothing leaks, but put the tenant in the tag if the
  extra misses matter.
- **The separator is `.`, not `:`.** PSR-6 reserves `{}()/\@:` in cache keys, so
  the conventional `tenant:acme:key` form throws on every call.
- **`clear()` is scoped to the active tenant**, and is *refused* on a plain
  PSR-6 pool that cannot clear by prefix — silently wiping every tenant's cache
  during a routine `cache:clear` is not a good default.

## Messenger

Optional, off by default. Requires `symfony/messenger`.

```yaml
multi_tenancy:
    messenger:
        enabled: true
```

The middleware stamps the active tenant on dispatch and re-establishes it for
the duration of the handler on consumption. The bundle puts it first on every
bus. To limit it to some of them, name them:

```yaml
multi_tenancy:
    messenger:
        enabled: true
        buses: [command.bus]
```

Leave out a bus that receives messages from systems that know nothing of
tenants.

**Without it, a handler runs under whatever tenant the worker last touched.**
That is worse than "no tenant": it is a plausible-looking *wrong* tenant, so the
handler reads and writes real data belonging to another customer, silently.

Two behaviours worth knowing:

- **A message arriving with no tenant stamp is refused.** Handling it in an
  arbitrary scope is the failure this exists to prevent. Set
  `require_stamp: false` if you have handlers that genuinely need no tenant —
  they then run with none, and fail closed at the first tenant-scoped query.
- **The stamp holds an identifier, not the tenant object**, and is re-resolved
  through the registry on consumption. Queues can be hours deep, so a tenant
  deactivated or removed after dispatch is rejected rather than resurrected from
  a stale snapshot.

To dispatch deliberately for another tenant — an admin action, say — add the
stamp yourself; an explicit stamp is never overwritten:

```php
$bus->dispatch(new Envelope($message, [new TenantStamp('acme')]));
```

## Console

```bash
bin/console tenant:list
```

`tenant:schema:audit` reports schema-level tenancy problems the runtime filter
cannot catch:

```bash
bin/console tenant:schema:audit
```

The filter constrains *reads*; it says nothing about whether the schema lets two
tenants collide. The classic case is `UNIQUE(slug)` on a tenant-aware entity —
correct for every query, and fine right up until a second tenant picks a slug the
first already used, at which point that tenant simply cannot save.

It reports as errors:

- a globally unique field or unique constraint on a `#[TenantAware]` entity that
  omits the tenant column
- a `#[TenantShared]` entity holding an association to tenant-owned data, which
  means the "global" row belongs to one tenant and is reachable from all others
- a `#[TenantAware]` entity whose tenant field is not mapped
- an entity carrying neither attribute

Exit code is non-zero when errors are found, so it drops straight into CI. It
reads ORM mapping metadata rather than a live database, so no provisioned schema
is needed. `--strict` also fails on warnings.

`tenant:each` runs any console command once per tenant, inside that tenant's
scope:

```bash
# migrate every active tenant
bin/console tenant:each --all -- 'doctrine:migrations:migrate --no-interaction'

# just two of them
bin/console tenant:each --tenant=acme --tenant=globex -- 'app:backfill'

# see what would run
bin/console tenant:each --all --dry-run -- 'app:backfill'
```

It is generic rather than a `tenant:migrate` command so it also covers cache
warming, fixtures and backfills — and so applications on the discriminator
strategy are not forced to install `doctrine/migrations`.

Three behaviours are deliberate:

- **There is no default selection.** `--tenant` or `--all` is required. A command
  that silently assumes "all tenants" is how something meant for one tenant
  reaches every tenant.
- **An unknown identifier aborts before any work starts**, so a typo cannot
  quietly mean "one fewer tenant migrated".
- **A failing tenant does not stop the rest.** One broken migration must not
  leave the remaining tenants unmigrated. Failures are collected, reported per
  tenant, and the exit code is non-zero. Pass `--stop-on-failure` to opt out.

## Extension points

### A custom resolver

Tag any `TenantResolverInterface` with `multi_tenancy.resolver`. Higher priority
runs first; the first resolver returning non-null wins.

```php
final class PathPrefixTenantResolver implements TenantResolverInterface
{
    public function __construct(private TenantRegistryInterface $registry) {}

    public function supports(ResolutionContext $context): bool
    {
        // No Request outside HTTP — console commands and message handlers
        // share this interface, so never assume one exists.
        return $context->isHttp();
    }

    public function resolve(ResolutionContext $context): ?TenantInterface
    {
        if (!preg_match('#^/t/([a-z0-9-]+)#', $context->request->getPathInfo(), $m)) {
            return null;   // "not applicable" — try the next resolver
        }

        return $this->registry->findByIdentifier($m[1]);
    }
}
```

```yaml
services:
    App\Tenant\PathPrefixTenantResolver:
        tags:
            - { name: multi_tenancy.resolver, priority: 50 }
```

Returning `null` means "not applicable, try the next one". Returning an inactive
tenant aborts the chain with an exception rather than falling through — a
suspended tenant must not be quietly resolved by a lower-priority path.

### A custom registry

Override the `TenantRegistryInterface` alias. The Doctrine-backed registry is
the default when `registry.entity` is set; anything else (a config file, a
remote service) is a matter of implementing three methods.

### A custom isolation strategy

Implement `TenantIsolationStrategyInterface` and alias
`TenantIsolationStrategyInterface` to it. **`activate()` and `deactivate()` must
not be called directly** — `TenantContext::runFor()` owns the EntityManager
clearing that makes a switch safe, and a strategy invoked outside it swaps the
data source while leaving the identity map populated.

## Known limitations

- **Raw DBAL bypasses the filter entirely.** Anything built with
  `Connection::executeQuery()` or the DBAL query builder is unfiltered. Use the
  ORM, or scope such queries by hand. Under `strategy: database` such a query
  does reach the active tenant's database, but with no tenant active it runs on
  the default database instead of being refused.
- **Only the default entity manager is protected.** Entities on any other
  manager are neither filtered nor switched.
- **Unique constraints must include the tenant column.** A `UNIQUE(slug)` that
  should be `UNIQUE(tenant_id, slug)` breaks the first time two tenants pick the
  same slug. `tenant:schema:audit` finds these.
- **Cross-tenant foreign keys surface as `EntityNotFoundException`** when the
  association is touched, far from the cause.
- **The header resolver is disabled by default.** A client-supplied header
  naming the tenant is a one-header privilege escalation unless stripped at the
  edge proxy. Enable it only behind a proxy you control.

## Configuration reference

```yaml
multi_tenancy:
    preset: ~                        # api | web — a starting point, always overridable
    strategy: discriminator          # discriminator | database | none
    unmarked_entities: strict        # strict | allow
    shared_owner: ~                  # tenant whose rows all may read; discriminator only
    database:                        # strategy: database only
        dsn_template: ~              # must contain %%identifier%%
        max_connections: 5
    registry:
        entity: ~                    # Doctrine entity implementing TenantInterface
        identifier_field: identifier
        entity_manager: ~            # required with strategy: database
    resolvers:
        explicit:
            enabled: true            # --tenant, Messenger stamps, tests
        header:
            enabled: false           # see limitations
            name: X-Tenant-Id
        subdomain:
            enabled: true
            base_domain: ~           # required when enabled
    cache:
        enabled: false               # requires symfony/cache
        pools: []                    # service ids to make tenant-aware
        shared_prefix: shared        # namespace used with no tenant active
    messenger:
        enabled: false               # requires symfony/messenger
        require_stamp: true          # refuse messages with no tenant stamp
        buses: []                    # bus ids; empty means all
    security:
        enabled: false               # requires symfony/security-bundle
        membership_provider: ~       # service id, required when enabled
        api:
            enabled: false
            header_policy: require_match   # require_match | reject | ignore
            header_name: X-Tenant-Id
            require_claim: true      # a token with no tenant is not valid everywhere
            issuer:
                enabled: false   # validate `iss` against the tenant's realm
                provider: ~      # service id; defaults to reading TenantIssuerAware
                claim: iss
    doctrine:
        filter_name: tenant
        write_protection: true       # reject cross-tenant inserts/updates/deletes
```

## Versioning

Semantic versioning. Within `1.x`:

- The interfaces under `Security/`, `Resolver/`, `Tenant/` and `Isolation/` are
  what you implement or type against — breaking them means a major version.
- Classes marked `@internal`, and the isolation strategies' `activate()` /
  `deactivate()`, are not public API. Call `TenantContext::runFor()` instead.
- Adding a config key with a safe default, or a new resolver or strategy, is a
  minor release.

Supported: PHP 8.3–8.5, Symfony 7.4 (LTS) and 8.x, Doctrine ORM 3.x. Every
combination runs in CI, including a lowest-dependency lane.

## Development

```bash
composer install
composer check      # everything below, as CI runs it
composer test
composer coverage   # fails below 100% of lines and methods; needs Xdebug or PCOV
composer stan       # PHPStan, level max with strict rules
composer cs         # coding standard (@Symfony); composer cs-fix applies it
```

`tests/Functional/` boots a real Symfony kernel for each strategy.

The `tests/Security/` suite is the point of the project: it pins down the
cross-tenant leaks, and each control was verified by mutation — breaking the
control on purpose and confirming the tests fail. If you change one of them,
check the tests still fail without it.

## Licence

MIT. See [LICENSE](LICENSE).

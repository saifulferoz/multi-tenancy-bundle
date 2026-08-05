# Multi-Tenancy Bundle

Multi-tenancy for Symfony with tenant-safe defaults.

Every isolation decision in this bundle was verified against real Doctrine and
Symfony behaviour rather than assumed; the reasoning is recorded in
[PLAN.md](PLAN.md) and the phase contracts.

## Status

| Phase | State |
| --- | --- |
| Tenant context, resolvers, registry | done |
| Discriminator isolation + write protection | done |
| DI wiring | done |
| Multi-database isolation | planned |
| Per-tenant auth & RBAC | planned |
| API (stateless) auth | planned |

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
# config/packages/multi_tenancy.yaml
multi_tenancy:
    strategy: discriminator
    registry:
        entity: App\Entity\Tenant
    resolvers:
        subdomain:
            base_domain: app.example.com
```

`base_domain` is required. The tenant label is found by stripping this suffix;
guessing it by counting dots breaks on multi-label suffixes such as `co.uk` and
on staging hosts like `acme.staging.app.example.com`.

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

#[ORM\Entity]
#[TenantAware]                      // scoped to one tenant
class Invoice
{
    #[ORM\Column(name: 'tenant_id')]
    public ?int $tenantId = null;   // assigned automatically on insert
}

#[ORM\Entity]
#[TenantShared]                     // global reference data
class Currency {}
```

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

## Known limitations

- **Raw DBAL bypasses the filter entirely.** Anything built with
  `Connection::executeQuery()` or the DBAL query builder is unfiltered. Use the
  ORM, or scope such queries by hand.
- **Unique constraints must include the tenant column.** A `UNIQUE(slug)` that
  should be `UNIQUE(tenant_id, slug)` breaks the first time two tenants pick the
  same slug.
- **Cross-tenant foreign keys surface as `EntityNotFoundException`** when the
  association is touched, far from the cause.
- **The header resolver is disabled by default.** A client-supplied header
  naming the tenant is a one-header privilege escalation unless stripped at the
  edge proxy. Enable it only behind a proxy you control.

## Configuration reference

```yaml
multi_tenancy:
    strategy: discriminator          # discriminator | none
    unmarked_entities: strict        # strict | allow
    registry:
        entity: ~                    # Doctrine entity implementing TenantInterface
        identifier_field: identifier
    resolvers:
        explicit:
            enabled: true            # --tenant, Messenger stamps, tests
        header:
            enabled: false           # see limitations
            name: X-Tenant-Id
        subdomain:
            enabled: true
            base_domain: ~           # required when enabled
    doctrine:
        filter_name: tenant
        write_protection: true       # reject cross-tenant inserts/updates/deletes
```

## Development

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpstan analyse
```

<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Doctrine;

use Doctrine\ORM\Mapping as ORM;

/**
 * Supplies the tenant column and its accessor, so a tenant-scoped entity needs
 * only the #[TenantAware] attribute and this trait.
 *
 * Without it every tenant-aware entity repeats the same four things: the
 * attribute, the TenantOwnedInterface implementation, the mapped column and the
 * getter. The interface is the one people forget, and forgetting it is silent -
 * TenantPermissionVoter cannot tell a tenant-owned subject from a value object,
 * so its ownership check degrades to "permission alone" with no warning.
 *
 * The property is nullable because it is unset until the entity is first
 * flushed: TenantWriteListener assigns it from the active tenant on insert. A
 * null value is never treated as "belongs to every tenant" - the voter denies
 * it, and the write listener refuses to flush it without an active tenant.
 *
 * Use #[TenantAware(field: '...')] with your own property instead if you need a
 * different column name or a non-integer tenant key.
 */
trait TenantOwnedTrait
{
    #[ORM\Column(name: 'tenant_id', type: 'integer', nullable: true)]
    protected ?int $tenantId = null;

    public function getTenantId(): string|int|null
    {
        return $this->tenantId;
    }
}

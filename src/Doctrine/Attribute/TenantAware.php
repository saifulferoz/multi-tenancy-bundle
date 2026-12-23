<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Doctrine\Attribute;

/**
 * Marks an entity as belonging to exactly one tenant.
 *
 * The named field is constrained by the discriminator filter on read, assigned
 * from the active tenant on insert, and checked on every flush.
 *
 * With readShared, every tenant also reads the rows of the tenant named in
 * multi_tenancy.shared_owner. Only that tenant can write them. Without a
 * shared_owner the option has no effect.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class TenantAware
{
    public function __construct(
        public string $field = 'tenantId',
        public bool $readShared = false,
    ) {
    }
}

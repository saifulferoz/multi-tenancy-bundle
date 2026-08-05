<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Doctrine\Attribute;

/**
 * Marks an entity as belonging to exactly one tenant.
 *
 * The named field is constrained by the discriminator filter on read, assigned
 * from the active tenant on insert, and checked on every flush.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class TenantAware
{
    public function __construct(
        public string $field = 'tenantId',
    ) {
    }
}

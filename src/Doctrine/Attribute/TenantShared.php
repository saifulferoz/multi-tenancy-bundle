<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Doctrine\Attribute;

/**
 * Marks an entity as global reference data shared by every tenant: currencies,
 * country codes, plan definitions.
 *
 * Deliberately explicit rather than inferred. An unmarked entity is a
 * configuration error under the default strict policy, because silently not
 * filtering is how tenant leaks ship.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class TenantShared
{
}

<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Doctrine;

enum TenantMapping
{
    /** Scoped to one tenant: filtered on read, assigned and checked on write. */
    case Aware;

    /** Global reference data, deliberately exempt from filtering. */
    case Shared;

    /** Neither attribute present. Treated per the configured policy. */
    case Unmarked;
}

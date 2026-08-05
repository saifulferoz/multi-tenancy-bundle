<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Security\Api;

enum HeaderPolicy: string
{
    /**
     * Default. If a tenant header is present it must match the token claim.
     * Disagreement is either misconfiguration or an attack, so it is rejected
     * rather than silently resolved in favour of one side.
     */
    case RequireMatch = 'require_match';

    /** Any tenant header on an authenticated request is rejected outright. */
    case Reject = 'reject';

    /** The header is ignored entirely; the token claim is the only source. */
    case Ignore = 'ignore';
}

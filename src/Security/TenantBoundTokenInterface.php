<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Security;

/**
 * A token that records which tenant it was issued for.
 *
 * A stock Symfony token stores the user identifier, roles and firewall name -
 * and nothing that identifies a tenant. With a session cookie shared across
 * subdomains, a session established on one tenant deserializes intact on
 * another, so a user authenticated anywhere is authenticated everywhere.
 */
interface TenantBoundTokenInterface
{
    public function getTenantId(): string|int|null;
}

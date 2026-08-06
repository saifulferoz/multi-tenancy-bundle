<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Security\Api;

/**
 * Implemented by a tenant entity that stores its own identity provider issuer.
 *
 * The usual arrangement: one Keycloak realm per tenant, with the realm's issuer
 * URL held as a column on the tenant row.
 */
interface TenantIssuerAware
{
    public function getIssuer(): ?string;
}

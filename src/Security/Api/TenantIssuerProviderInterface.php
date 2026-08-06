<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Security\Api;

use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

/**
 * Supplies the token issuer a tenant's identity provider is expected to use.
 *
 * With one realm per tenant, the issuer is what actually binds a token to a
 * tenant. The tenant claim inside the token does not: any realm the application
 * trusts can mint a token carrying any claim value, so a token from tenant B's
 * realm claiming to be tenant A is correctly signed and passes a claim check.
 * Only the issuer distinguishes them.
 */
interface TenantIssuerProviderInterface
{
    /**
     * @return string|null the exact `iss` value expected for this tenant, or
     *                     null when the tenant has no dedicated issuer
     */
    public function getIssuer(TenantInterface $tenant): ?string;
}

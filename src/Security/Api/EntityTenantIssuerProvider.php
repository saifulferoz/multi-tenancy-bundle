<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Security\Api;

use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

/**
 * Reads the expected issuer from the tenant entity itself.
 *
 * The default when tenants store their realm URL as a column. Applications
 * holding that mapping elsewhere - a config file, a secrets store - implement
 * TenantIssuerProviderInterface directly instead.
 */
final class EntityTenantIssuerProvider implements TenantIssuerProviderInterface
{
    public function getIssuer(TenantInterface $tenant): ?string
    {
        if (!$tenant instanceof TenantIssuerAware) {
            return null;
        }

        $issuer = $tenant->getIssuer();

        // An empty string is a half-configured tenant, not "no issuer". Treat
        // it as absent so the listener's fail-closed path handles it rather
        // than comparing against "".
        return '' === $issuer ? null : $issuer;
    }
}

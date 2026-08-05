<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Security;

/**
 * Token attribute keys, for authenticators that cannot implement
 * TenantBoundTokenInterface on their token class.
 */
final class TenantTokenAttributes
{
    public const string TENANT_ID = 'multi_tenancy.tenant_id';
}

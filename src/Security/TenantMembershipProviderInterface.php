<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Security;

use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

interface TenantMembershipProviderInterface
{
    /**
     * @return TenantMembershipInterface|null null when the user has no
     *                                        membership in this tenant, which
     *                                        means "not authenticated here"
     */
    public function findMembership(string $userIdentifier, TenantInterface $tenant): ?TenantMembershipInterface;
}

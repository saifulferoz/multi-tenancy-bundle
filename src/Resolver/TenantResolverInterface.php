<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Resolver;

use Feroz\MultiTenancyBundle\Tenant\ResolutionContext;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

interface TenantResolverInterface
{
    /**
     * @return TenantInterface|null null means "not applicable", try the next resolver
     */
    public function resolve(ResolutionContext $context): ?TenantInterface;

    /**
     * Separate from resolve() so the chain can log why each resolver declined.
     * Without it, "no tenant resolved" is undebuggable in production.
     */
    public function supports(ResolutionContext $context): bool;
}

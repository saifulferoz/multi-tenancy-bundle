<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Resolver;

use Feroz\MultiTenancyBundle\Tenant\Registry\TenantRegistryInterface;
use Feroz\MultiTenancyBundle\Tenant\ResolutionContext;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

/**
 * Resolves the tenant named explicitly in the context: the console --tenant
 * option, a Messenger stamp, or a test fixture. Highest priority, because an
 * explicit instruction should win over anything inferred from a request.
 */
final class ExplicitTenantResolver implements TenantResolverInterface
{
    public function __construct(
        private readonly TenantRegistryInterface $registry,
    ) {
    }

    public function supports(ResolutionContext $context): bool
    {
        return null !== $context->explicitIdentifier;
    }

    public function resolve(ResolutionContext $context): ?TenantInterface
    {
        if (null === $context->explicitIdentifier) {
            return null;
        }

        return $this->registry->findByIdentifier($context->explicitIdentifier);
    }
}

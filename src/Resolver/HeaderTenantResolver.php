<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Resolver;

use Feroz\MultiTenancyBundle\Tenant\Registry\TenantRegistryInterface;
use Feroz\MultiTenancyBundle\Tenant\ResolutionContext;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

/**
 * Resolves the tenant from a request header.
 *
 * DISABLED BY DEFAULT. A client-supplied header naming the tenant is a
 * one-header privilege escalation unless the edge proxy strips it from
 * inbound requests. Enabling this requires trusted_proxies to be configured
 * and the header to be stripped at the edge.
 *
 * On authenticated API requests the token claim is authoritative and this
 * header is at most advisory - see PHASE-6-API-CONTRACTS.md section 2.
 */
final class HeaderTenantResolver implements TenantResolverInterface
{
    public const string DEFAULT_HEADER = 'X-Tenant-Id';

    public function __construct(
        private readonly TenantRegistryInterface $registry,
        private readonly string $headerName = self::DEFAULT_HEADER,
    ) {
    }

    public function supports(ResolutionContext $context): bool
    {
        return $context->isHttp() && $context->request?->headers->has($this->headerName);
    }

    public function resolve(ResolutionContext $context): ?TenantInterface
    {
        if (!$this->supports($context)) {
            return null;
        }

        $identifier = $context->request?->headers->get($this->headerName);

        if (null === $identifier || '' === $identifier) {
            return null;
        }

        return $this->registry->findByIdentifier($identifier);
    }
}

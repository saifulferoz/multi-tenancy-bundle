<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Resolver;

use Feroz\MultiTenancyBundle\Tenant\Registry\TenantRegistryInterface;
use Feroz\MultiTenancyBundle\Tenant\ResolutionContext;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;

/**
 * Resolves "acme" from acme.app.example.com.
 *
 * The base domain must be configured. Counting dots to find the subdomain
 * breaks on multi-label suffixes (foo.co.uk) and on staging hosts
 * (acme.staging.app.example.com), so we only ever strip a configured suffix.
 */
final class SubdomainTenantResolver implements TenantResolverInterface
{
    public function __construct(
        private readonly TenantRegistryInterface $registry,
        private readonly string $baseDomain,
    ) {
    }

    public function supports(ResolutionContext $context): bool
    {
        return $context->isHttp();
    }

    public function resolve(ResolutionContext $context): ?TenantInterface
    {
        if (!$context->isHttp()) {
            return null;
        }

        try {
            $host = (string) $context->request?->getHost();
        } catch (SuspiciousOperationException) {
            // Malformed or untrusted Host header. Decline rather than let this
            // escape as a 500; a later resolver may still apply, and if none
            // does the request is rejected for having no tenant.
            return null;
        }

        $identifier = $this->extractSubdomain($host);

        if (null === $identifier) {
            return null;
        }

        return $this->registry->findByIdentifier($identifier);
    }

    private function extractSubdomain(string $host): ?string
    {
        // getHost() already lowercases and strips the port.
        $suffix = '.'.ltrim($this->baseDomain, '.');

        if (!str_ends_with($host, $suffix)) {
            return null;
        }

        $label = substr($host, 0, -\strlen($suffix));

        // Only a single leading label is a tenant. "acme.staging" under base
        // domain "example.com" is a staging host, not a tenant called
        // "acme.staging" - refuse rather than guess.
        if ('' === $label || str_contains($label, '.')) {
            return null;
        }

        return $label;
    }
}

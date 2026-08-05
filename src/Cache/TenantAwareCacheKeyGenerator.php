<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Cache;

use Feroz\MultiTenancyBundle\Tenant\TenantContextInterface;

/**
 * Builds the per-tenant cache key prefix.
 *
 * The separator is "." rather than the conventional ":" because PSR-6 reserves
 * "{}()/\@:" in cache keys - a ":" separator throws InvalidArgumentException on
 * every call. Verified against symfony/cache's CacheItem::validateKey().
 */
final class TenantAwareCacheKeyGenerator
{
    public const string SEPARATOR = '.';

    public function __construct(
        private readonly TenantContextInterface $tenantContext,
        private readonly string $sharedPrefix = 'shared',
    ) {
    }

    /**
     * Returns the prefix for the active tenant, or the shared prefix when none
     * is active.
     *
     * Deliberately does not throw without a tenant. Symfony caches plenty of
     * things before any tenant is resolved - the router, container metadata,
     * validator mappings - and those are genuinely global. Prefixing them under
     * a distinct namespace keeps them out of every tenant's space without
     * making the cache unusable outside a request.
     */
    public function prefix(): string
    {
        $tenant = $this->tenantContext->getTenantOrNull();

        return null === $tenant
            ? $this->sharedPrefix.self::SEPARATOR
            : (string) $tenant->getId().self::SEPARATOR;
    }

    public function prefixKey(string $key): string
    {
        return $this->prefix().$key;
    }

    /**
     * Strips the prefix so callers see the key they asked for.
     */
    public function stripPrefix(string $prefixedKey): string
    {
        $prefix = $this->prefix();

        return str_starts_with($prefixedKey, $prefix)
            ? substr($prefixedKey, \strlen($prefix))
            : $prefixedKey;
    }
}

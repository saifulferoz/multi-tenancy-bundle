<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Cache;

use Feroz\MultiTenancyBundle\Tenant\TenantContextInterface;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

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

        return (null === $tenant ? $this->sharedPrefix : $this->namespaceOf($tenant)).self::SEPARATOR;
    }

    /**
     * Encodes the id so that no two tenants, and no tenant and the shared
     * namespace, can produce the same key. Integer ids and UUIDs are unchanged.
     */
    private function namespaceOf(TenantInterface $tenant): string
    {
        $namespace = str_replace(self::SEPARATOR, '%2E', rawurlencode((string) $tenant->getId()));

        // rawurlencode() never emits "%%", so this cannot clash either.
        return $namespace === $this->sharedPrefix ? '%%'.$namespace : $namespace;
    }

    public function prefixKey(string $key): string
    {
        return $this->prefix().$key;
    }
}

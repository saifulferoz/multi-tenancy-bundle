<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Cache;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * Picks the decorator that offers everything the wrapped pool offers.
 *
 * Decided on the real object: a pool's class is not known while the container
 * is being built, because FrameworkBundle assembles pools from templates.
 *
 * @internal
 */
final class TenantAwareCachePoolFactory
{
    public static function decorate(
        CacheItemPoolInterface $pool,
        TenantAwareCacheKeyGenerator $keys,
    ): CacheItemPoolInterface {
        return match (true) {
            $pool instanceof TagAwareAdapterInterface && $pool instanceof TagAwareCacheInterface => new TenantAwareTagAwareAdapter($pool, $keys),
            $pool instanceof AdapterInterface && $pool instanceof CacheInterface => new TenantAwareAdapter($pool, $keys),
            default => new TenantAwareCachePool($pool, $keys),
        };
    }
}

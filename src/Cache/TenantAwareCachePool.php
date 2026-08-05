<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Cache;

use Feroz\MultiTenancyBundle\Exception\UnscopedCacheClearException;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;

/**
 * Namespaces every cache key by the active tenant.
 *
 * A shared cache backend with unprefixed keys is a cross-tenant leak that no
 * amount of Doctrine filtering catches: the ORM never sees the read. Two
 * tenants caching "dashboard.stats" get each other's numbers.
 *
 * The prefix is resolved per call, not fixed at construction. Symfony's own
 * ProxyAdapter takes a namespace in its constructor, which cannot work here -
 * the container builds the pool once, and the tenant changes per request and
 * per message on a long-running worker.
 */
final class TenantAwareCachePool implements CacheItemPoolInterface
{
    public function __construct(
        private readonly CacheItemPoolInterface $decorated,
        private readonly TenantAwareCacheKeyGenerator $keys,
    ) {
    }

    public function getItem(string $key): CacheItemInterface
    {
        return $this->decorated->getItem($this->keys->prefixKey($key));
    }

    /**
     * @param array<string> $keys
     *
     * @return iterable<string, CacheItemInterface>
     */
    public function getItems(array $keys = []): iterable
    {
        if ([] === $keys) {
            return $this->decorated->getItems([]);
        }

        // Callers index the result by the key they passed in, so the prefix has
        // to come back off on the way out. Returning prefixed keys here is the
        // subtle failure: lookups silently miss rather than erroring.
        $map = [];

        foreach ($keys as $key) {
            $map[$this->keys->prefixKey($key)] = $key;
        }

        foreach ($this->decorated->getItems(array_keys($map)) as $prefixed => $item) {
            yield $map[$prefixed] ?? $this->keys->stripPrefix((string) $prefixed) => $item;
        }
    }

    public function hasItem(string $key): bool
    {
        return $this->decorated->hasItem($this->keys->prefixKey($key));
    }

    /**
     * Clears only the active tenant's namespace.
     *
     * Symfony's AdapterInterface widens PSR-6's clear() to take a prefix; on a
     * plain PSR-6 pool there is no such affordance, so the call would wipe
     * every tenant. That is refused rather than performed: silently clearing
     * other tenants' caches on a routine cache:clear is not a tradeoff worth
     * making by default.
     */
    public function clear(): bool
    {
        if ($this->decorated instanceof AdapterInterface) {
            return $this->decorated->clear($this->keys->prefix());
        }

        throw UnscopedCacheClearException::forPool($this->decorated::class);
    }

    public function deleteItem(string $key): bool
    {
        return $this->decorated->deleteItem($this->keys->prefixKey($key));
    }

    /**
     * @param array<string> $keys
     */
    public function deleteItems(array $keys): bool
    {
        return $this->decorated->deleteItems(
            array_map($this->keys->prefixKey(...), $keys),
        );
    }

    public function save(CacheItemInterface $item): bool
    {
        // The item already carries the prefix: it came from getItem() above.
        return $this->decorated->save($item);
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        return $this->decorated->saveDeferred($item);
    }

    public function commit(): bool
    {
        return $this->decorated->commit();
    }
}

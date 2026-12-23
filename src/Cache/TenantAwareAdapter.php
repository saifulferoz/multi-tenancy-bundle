<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Cache;

use Psr\Cache\CacheItemInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\Cache\ResettableInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * TenantAwareCachePool for Symfony's own pools.
 *
 * Services type-hint CacheInterface or AdapterInterface as often as PSR-6. A
 * decorator offering only PSR-6 would break every one of them.
 */
class TenantAwareAdapter implements AdapterInterface, CacheInterface, PruneableInterface, ResettableInterface
{
    public function __construct(
        private readonly AdapterInterface&CacheInterface $decorated,
        private readonly TenantAwareCacheKeyGenerator $keys,
    ) {
    }

    /**
     * @param array<array-key, mixed>|null $metadata
     */
    public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
    {
        return $this->decorated->get($this->keys->prefixKey($key), $callback, $beta, $metadata);
    }

    public function delete(string $key): bool
    {
        return $this->decorated->delete($this->keys->prefixKey($key));
    }

    public function getItem(mixed $key): CacheItem
    {
        return $this->decorated->getItem($this->keys->prefixKey($key));
    }

    /**
     * @param array<string> $keys
     *
     * @return iterable<string, CacheItem>
     */
    public function getItems(array $keys = []): iterable
    {
        // Prefixed here rather than inside the generator, which would run only
        // when iterated and could by then see another tenant.
        $callerKeys = [];

        foreach ($keys as $key) {
            $callerKeys[$this->keys->prefixKey($key)] = $key;
        }

        return self::restoreKeys($this->decorated->getItems(array_keys($callerKeys)), $callerKeys);
    }

    public function hasItem(string $key): bool
    {
        return $this->decorated->hasItem($this->keys->prefixKey($key));
    }

    /**
     * Clears only the active tenant's namespace.
     */
    public function clear(string $prefix = ''): bool
    {
        return $this->decorated->clear($this->keys->prefixKey($prefix));
    }

    public function deleteItem(string $key): bool
    {
        return $this->decorated->deleteItem($this->keys->prefixKey($key));
    }

    public function deleteItems(array $keys): bool
    {
        return $this->decorated->deleteItems(array_map($this->keys->prefixKey(...), $keys));
    }

    public function save(CacheItemInterface $item): bool
    {
        // The item was fetched through this pool, so its key has the prefix.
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

    /**
     * Prunes expired entries of every tenant. It discloses nothing, and a
     * cron job has no tenant of its own.
     */
    public function prune(): bool
    {
        return !$this->decorated instanceof PruneableInterface || $this->decorated->prune();
    }

    public function reset(): void
    {
        if ($this->decorated instanceof ResettableInterface) {
            $this->decorated->reset();
        }
    }

    /**
     * @param iterable<string, CacheItem> $items
     * @param array<string, string>       $callerKeys
     *
     * @return iterable<string, CacheItem>
     */
    private static function restoreKeys(iterable $items, array $callerKeys): iterable
    {
        foreach ($items as $prefixed => $item) {
            yield $callerKeys[$prefixed] => $item;
        }
    }
}

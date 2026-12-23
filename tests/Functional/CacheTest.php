<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Functional;

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Applications type-hint Symfony's cache contracts, not only PSR-6, so the
 * decorator has to stand in for whatever pool it wraps.
 */
final class CacheTest extends FunctionalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->bootDiscriminator(
            ['cache' => ['enabled' => true, 'pools' => ['cache.app', 'cache.tagged']]],
            ['cache' => ['pools' => ['cache.tagged' => ['adapter' => 'cache.adapter.filesystem', 'tags' => true]]]],
        );
    }

    public function testTheSameKeyHoldsADifferentValuePerTenant(): void
    {
        $cache = $this->service(CacheInterface::class, 'cache.app');

        self::assertSame('acme', $this->remember($cache, 'acme'));
        self::assertSame('globex', $this->remember($cache, 'globex'));
        self::assertSame('acme', $this->remember($cache, 'acme'));
    }

    public function testDeletingAKeyAffectsOnlyTheActiveTenant(): void
    {
        $cache = $this->service(CacheInterface::class, 'cache.app');
        $this->remember($cache, 'acme');
        $this->remember($cache, 'globex');

        $this->context()->runFor($this->tenant('acme'), static fn (): bool => $cache->delete('stats'));

        self::assertFalse($this->has('cache.app', 'acme'));
        self::assertTrue($this->has('cache.app', 'globex'));
    }

    public function testClearingAffectsOnlyTheActiveTenant(): void
    {
        $this->remember($this->service(CacheInterface::class, 'cache.app'), 'acme');
        $this->remember($this->service(CacheInterface::class, 'cache.app'), 'globex');

        $this->context()->runFor(
            $this->tenant('acme'),
            fn (): bool => $this->service(CacheItemPoolInterface::class, 'cache.app')->clear(),
        );

        self::assertFalse($this->has('cache.app', 'acme'));
        self::assertTrue($this->has('cache.app', 'globex'));
    }

    public function testATagAwarePoolStaysTagAware(): void
    {
        $cache = $this->service(TagAwareCacheInterface::class, 'cache.tagged');
        self::assertInstanceOf(TagAwareAdapterInterface::class, $cache);

        $build = static function (ItemInterface $item): string {
            $item->tag('datasets');

            return 'value';
        };
        $this->context()->runFor($this->tenant('acme'), static fn (): mixed => $cache->get('stats', $build));
        self::assertTrue($this->has('cache.tagged', 'acme'));

        $this->context()->runFor($this->tenant('acme'), static fn (): bool => $cache->invalidateTags(['datasets']));

        self::assertFalse($this->has('cache.tagged', 'acme'));
    }

    public function testThePoolCanStillBePrunedAndReset(): void
    {
        $pool = $this->service(PruneableInterface::class, 'cache.app');
        self::assertTrue($pool->prune());

        // Symfony resets every pool between messages and requests.
        $this->service(ResetInterface::class, 'services_resetter')->reset();
        self::assertSame('acme', $this->remember($this->service(CacheInterface::class, 'cache.app'), 'acme'));
    }

    private function remember(CacheInterface $cache, string $tenant): mixed
    {
        return $this->context()->runFor(
            $this->tenant($tenant),
            static fn (): mixed => $cache->get('stats', static fn (): string => $tenant),
        );
    }

    private function has(string $pool, string $tenant): bool
    {
        return $this->context()->runFor(
            $this->tenant($tenant),
            fn (): bool => $this->service(CacheItemPoolInterface::class, $pool)->hasItem('stats'),
        );
    }

    public function testThePsr6MethodsAreScopedToo(): void
    {
        $pool = $this->service(CacheItemPoolInterface::class, 'cache.app');

        $this->context()->runFor($this->tenant('acme'), static function () use ($pool): void {
            foreach (['one', 'two', 'three'] as $key) {
                $pool->saveDeferred($pool->getItem($key)->set('acme '.$key));
            }
            $pool->commit();
            $pool->save($pool->getItem('four')->set('acme four'));
            $pool->deleteItem('one');
            $pool->deleteItems(['two']);
        });

        $read = static function () use ($pool): array {
            $values = [];
            foreach ($pool->getItems(['one', 'two', 'three', 'four']) as $key => $item) {
                self::assertIsString($key);
                self::assertInstanceOf(CacheItemInterface::class, $item);
                $values[$key] = $item->get();
            }

            // PSR-6 promises no particular order.
            ksort($values);

            return $values;
        };

        self::assertSame(
            ['four' => 'acme four', 'one' => null, 'three' => 'acme three', 'two' => null],
            $this->context()->runFor($this->tenant('acme'), $read),
        );
        self::assertSame(
            ['four' => null, 'one' => null, 'three' => null, 'two' => null],
            $this->context()->runFor($this->tenant('globex'), $read),
        );
    }
}

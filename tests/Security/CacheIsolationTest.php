<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security;

use Feroz\MultiTenancyBundle\Cache\TenantAwareCacheKeyGenerator;
use Feroz\MultiTenancyBundle\Cache\TenantAwareCachePool;
use Feroz\MultiTenancyBundle\Exception\UnscopedCacheClearException;
use Feroz\MultiTenancyBundle\Isolation\NullIsolationStrategy;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use Feroz\MultiTenancyBundle\Tenant\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * A shared cache backend with unprefixed keys leaks across tenants, and no
 * amount of Doctrine filtering catches it: the ORM never sees the read.
 */
#[CoversClass(UnscopedCacheClearException::class)]
#[CoversClass(NullIsolationStrategy::class)]
#[CoversClass(Tenant::class)]
#[CoversClass(TenantContext::class)]
#[CoversClass(TenantAwareCachePool::class)]
#[CoversClass(TenantAwareCacheKeyGenerator::class)]
final class CacheIsolationTest extends TestCase
{
    private ArrayAdapter $backend;
    private TenantContext $context;
    private TenantAwareCachePool $pool;

    private Tenant $acme;
    private Tenant $globex;

    protected function setUp(): void
    {
        $this->acme = new Tenant(1, 'acme');
        $this->globex = new Tenant(2, 'globex');

        $this->backend = new ArrayAdapter();
        $this->context = new TenantContext(new NullIsolationStrategy());
        $this->pool = new TenantAwareCachePool(
            $this->backend,
            new TenantAwareCacheKeyGenerator($this->context),
        );
    }

    private function store(Tenant $tenant, string $key, string $value): void
    {
        $this->context->runFor($tenant, function () use ($key, $value): void {
            $item = $this->pool->getItem($key);
            $item->set($value);
            $this->pool->save($item);
        });
    }

    private function read(Tenant $tenant, string $key): mixed
    {
        return $this->context->runFor($tenant, fn (): mixed => $this->pool->getItem($key)->get());
    }

    /**
     * The scenario the whole class exists for: the same key, two tenants.
     */
    public function testTheSameKeyHoldsDifferentValuesPerTenant(): void
    {
        $this->store($this->acme, 'dashboard.stats', 'ACME-NUMBERS');
        $this->store($this->globex, 'dashboard.stats', 'GLOBEX-NUMBERS');

        self::assertSame('ACME-NUMBERS', $this->read($this->acme, 'dashboard.stats'));
        self::assertSame('GLOBEX-NUMBERS', $this->read($this->globex, 'dashboard.stats'));
    }

    public function testOneTenantCannotSeeAnothersEntry(): void
    {
        $this->store($this->acme, 'secret', 'ACME-ONLY');

        $hit = $this->context->runFor(
            $this->globex,
            fn (): bool => $this->pool->getItem('secret')->isHit(),
        );

        self::assertFalse($hit, 'globex must not hit acme\'s cache entry');
    }

    public function testHasItemIsScopedToTheTenant(): void
    {
        $this->store($this->acme, 'thing', 'v');

        self::assertTrue($this->context->runFor($this->acme, fn (): bool => $this->pool->hasItem('thing')));
        self::assertFalse($this->context->runFor($this->globex, fn (): bool => $this->pool->hasItem('thing')));
    }

    public function testDeleteOnlyAffectsTheActiveTenant(): void
    {
        $this->store($this->acme, 'shared-name', 'ACME');
        $this->store($this->globex, 'shared-name', 'GLOBEX');

        $this->context->runFor($this->acme, fn (): bool => $this->pool->deleteItem('shared-name'));

        self::assertFalse($this->context->runFor($this->acme, fn (): bool => $this->pool->hasItem('shared-name')));
        self::assertSame('GLOBEX', $this->read($this->globex, 'shared-name'));
    }

    /**
     * Callers index the result by the key they passed in. Returning prefixed
     * keys is the subtle failure: lookups miss silently rather than erroring.
     */
    public function testGetItemsReturnsTheCallersKeys(): void
    {
        $this->store($this->acme, 'alpha', 'A');
        $this->store($this->acme, 'beta', 'B');

        $result = $this->context->runFor($this->acme, function (): array {
            $out = [];

            foreach ($this->pool->getItems(['alpha', 'beta']) as $key => $item) {
                $out[$key] = $item->get();
            }

            return $out;
        });

        self::assertSame(['alpha' => 'A', 'beta' => 'B'], $result);
    }

    public function testGetItemsIsScopedToTheTenant(): void
    {
        $this->store($this->acme, 'alpha', 'ACME-A');
        $this->store($this->globex, 'alpha', 'GLOBEX-A');

        $hits = $this->context->runFor($this->globex, function (): array {
            $out = [];

            foreach ($this->pool->getItems(['alpha']) as $key => $item) {
                $out[$key] = $item->get();
            }

            return $out;
        });

        self::assertSame(['alpha' => 'GLOBEX-A'], $hits);
    }

    public function testDeleteItemsIsScopedToTheTenant(): void
    {
        $this->store($this->acme, 'a', '1');
        $this->store($this->globex, 'a', '2');

        $this->context->runFor($this->acme, fn (): bool => $this->pool->deleteItems(['a']));

        self::assertSame('2', $this->read($this->globex, 'a'));
    }

    public function testDeferredSavesStayScoped(): void
    {
        $this->context->runFor($this->acme, function (): void {
            $item = $this->pool->getItem('deferred');
            $item->set('ACME-DEFERRED');
            $this->pool->saveDeferred($item);
            $this->pool->commit();
        });

        self::assertSame('ACME-DEFERRED', $this->read($this->acme, 'deferred'));
        self::assertFalse($this->context->runFor($this->globex, fn (): bool => $this->pool->hasItem('deferred')));
    }

    /**
     * PSR-6 reserves "{}()/\@:" in keys, so the conventional "tenant:acme:key"
     * separator throws on every call. The generator uses "." instead.
     */
    public function testPrefixedKeysAreValidPsr6Keys(): void
    {
        $this->context->runFor($this->acme, function (): void {
            // Would throw InvalidArgumentException if the separator were ":".
            $item = $this->pool->getItem('some.key');

            self::assertStringNotContainsString(':', $item->getKey());
        });
    }

    /**
     * Symfony caches the router, container metadata and validator mappings
     * before any tenant exists. Those are genuinely global, so the pool must
     * stay usable - under a namespace of their own.
     */
    public function testEntriesOutsideATenantScopeUseTheSharedNamespace(): void
    {
        $item = $this->pool->getItem('router.matcher');
        $item->set('GLOBAL');
        $this->pool->save($item);

        self::assertSame('GLOBAL', $this->pool->getItem('router.matcher')->get());
        self::assertFalse(
            $this->context->runFor($this->acme, fn (): bool => $this->pool->hasItem('router.matcher')),
            'shared entries must not appear inside a tenant scope',
        );
    }

    public function testClearOnlyEmptiesTheActiveTenant(): void
    {
        $this->store($this->acme, 'k', 'ACME');
        $this->store($this->globex, 'k', 'GLOBEX');

        $this->context->runFor($this->acme, fn (): bool => $this->pool->clear());

        self::assertFalse($this->context->runFor($this->acme, fn (): bool => $this->pool->hasItem('k')));
        self::assertSame('GLOBEX', $this->read($this->globex, 'k'), 'clear() must not touch another tenant');
    }

    /**
     * A plain PSR-6 pool cannot clear by prefix, so clearing would wipe every
     * tenant. Refused rather than performed silently.
     */
    public function testClearIsRefusedOnAPoolThatCannotScopeIt(): void
    {
        $pool = new TenantAwareCachePool(
            new PlainPsr6Pool(),
            new TenantAwareCacheKeyGenerator($this->context),
        );

        $this->expectException(UnscopedCacheClearException::class);

        $this->context->runFor($this->acme, fn (): bool => $pool->clear());
    }

    /**
     * "a" + "b.stats" and "a.b" + "stats" must not end up as the same key.
     */
    public function testAnIdContainingTheSeparatorCannotReachAnotherTenant(): void
    {
        $this->store(new Tenant('a', 'first'), 'b.stats', 'FIRST-ONLY');

        self::assertNull($this->read(new Tenant('a.b', 'second'), 'stats'));
    }

    public function testATenantNamedLikeTheSharedNamespaceIsStillSeparate(): void
    {
        $this->pool->save($this->pool->getItem('stats')->set('GLOBAL'));

        self::assertNull($this->read(new Tenant('shared', 'shared'), 'stats'));
    }

    public function testItemsReadLaterStillBelongToTheTenantThatAskedForThem(): void
    {
        $this->store($this->acme, 'stats', 'ACME');
        $this->store($this->globex, 'stats', 'GLOBEX');

        $items = $this->context->runFor($this->acme, fn (): iterable => $this->pool->getItems(['stats']));

        $values = $this->context->runFor($this->globex, static function () use ($items): array {
            $values = [];
            foreach ($items as $key => $item) {
                $values[$key] = $item->get();
            }

            return $values;
        });

        self::assertSame(['stats' => 'ACME'], $values);
    }
}

/**
 * PSR-6 only: no prefix-aware clear().
 */
final class PlainPsr6Pool implements CacheItemPoolInterface
{
    private ArrayAdapter $inner;

    public function __construct()
    {
        $this->inner = new ArrayAdapter();
    }

    public function getItem(string $key): CacheItemInterface
    {
        return $this->inner->getItem($key);
    }

    /**
     * @param array<string> $keys
     *
     * @return iterable<string, CacheItemInterface>
     */
    public function getItems(array $keys = []): iterable
    {
        return $this->inner->getItems($keys);
    }

    public function hasItem(string $key): bool
    {
        return $this->inner->hasItem($key);
    }

    public function clear(): bool
    {
        return $this->inner->clear();
    }

    public function deleteItem(string $key): bool
    {
        return $this->inner->deleteItem($key);
    }

    public function deleteItems(array $keys): bool
    {
        return $this->inner->deleteItems($keys);
    }

    public function save(CacheItemInterface $item): bool
    {
        return $this->inner->save($item);
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        return $this->inner->saveDeferred($item);
    }

    public function commit(): bool
    {
        return $this->inner->commit();
    }
}

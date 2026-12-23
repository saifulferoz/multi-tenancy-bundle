<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Unit\Resolver;

use Feroz\MultiTenancyBundle\Exception\InactiveTenantException;
use Feroz\MultiTenancyBundle\Resolver\TenantResolverChain;
use Feroz\MultiTenancyBundle\Resolver\TenantResolverInterface;
use Feroz\MultiTenancyBundle\Tenant\ResolutionContext;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(InactiveTenantException::class)]
#[CoversClass(ResolutionContext::class)]
#[CoversClass(Tenant::class)]
#[CoversClass(TenantResolverChain::class)]
final class TenantResolverChainTest extends TestCase
{
    public function testReturnsNullWhenNoResolverMatches(): void
    {
        $chain = new TenantResolverChain([new StubResolver(null), new StubResolver(null)]);

        self::assertNull($chain->resolve(ResolutionContext::empty()));
    }

    public function testFirstNonNullResolverWins(): void
    {
        $chain = new TenantResolverChain([
            new StubResolver(null),
            new StubResolver(new Tenant(1, 'acme')),
            new StubResolver(new Tenant(2, 'globex')),
        ]);

        self::assertSame('acme', $chain->resolve(ResolutionContext::empty())?->getIdentifier());
    }

    public function testStopsIteratingOnceResolved(): void
    {
        $later = new StubResolver(new Tenant(2, 'globex'));

        $chain = new TenantResolverChain([new StubResolver(new Tenant(1, 'acme')), $later]);
        $chain->resolve(ResolutionContext::empty());

        self::assertFalse($later->wasCalled, 'resolvers after a match must not run');
    }

    public function testSkipsResolversThatDoNotSupportTheContext(): void
    {
        $unsupported = new StubResolver(new Tenant(1, 'acme'), supports: false);

        $chain = new TenantResolverChain([$unsupported, new StubResolver(new Tenant(2, 'globex'))]);

        self::assertSame('globex', $chain->resolve(ResolutionContext::empty())?->getIdentifier());
        self::assertFalse($unsupported->wasCalled);
    }

    /**
     * An inactive tenant must abort resolution outright. Falling through to the
     * next resolver would let a suspended tenant be resolved by a
     * lower-priority path - a suspended-account bypass.
     */
    public function testInactiveTenantThrowsAndDoesNotFallThrough(): void
    {
        $fallback = new StubResolver(new Tenant(2, 'globex'));

        $chain = new TenantResolverChain([
            new StubResolver(new Tenant(1, 'suspended', active: false)),
            $fallback,
        ]);

        try {
            $chain->resolve(ResolutionContext::empty());
            self::fail('expected InactiveTenantException');
        } catch (InactiveTenantException) {
            // expected
        }

        self::assertFalse($fallback->wasCalled, 'must not fall through to a lower-priority resolver');
    }

    public function testAChainCanBeNestedInAnother(): void
    {
        $inner = new TenantResolverChain([new StubResolver(new Tenant(1, 'acme'))]);

        self::assertSame(
            'acme',
            (new TenantResolverChain([$inner]))->resolve(ResolutionContext::empty())?->getIdentifier(),
        );
    }
}

final class StubResolver implements TenantResolverInterface
{
    public bool $wasCalled = false;

    public function __construct(
        private readonly ?TenantInterface $tenant,
        private readonly bool $supports = true,
    ) {
    }

    public function supports(ResolutionContext $context): bool
    {
        return $this->supports;
    }

    public function resolve(ResolutionContext $context): ?TenantInterface
    {
        $this->wasCalled = true;

        return $this->tenant;
    }
}

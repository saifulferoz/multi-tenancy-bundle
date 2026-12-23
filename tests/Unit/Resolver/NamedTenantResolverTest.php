<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Unit\Resolver;

use Feroz\MultiTenancyBundle\Resolver\ExplicitTenantResolver;
use Feroz\MultiTenancyBundle\Resolver\HeaderTenantResolver;
use Feroz\MultiTenancyBundle\Tenant\Registry\InMemoryTenantRegistry;
use Feroz\MultiTenancyBundle\Tenant\ResolutionContext;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[CoversClass(InMemoryTenantRegistry::class)]
#[CoversClass(Tenant::class)]
#[CoversClass(ExplicitTenantResolver::class)]
#[CoversClass(HeaderTenantResolver::class)]
#[CoversClass(ResolutionContext::class)]
final class NamedTenantResolverTest extends TestCase
{
    private InMemoryTenantRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = new InMemoryTenantRegistry([new Tenant(1, 'acme')]);
    }

    public function testAnExplicitIdentifierIsResolved(): void
    {
        $resolver = new ExplicitTenantResolver($this->registry);
        $context = ResolutionContext::fromIdentifier('acme');

        self::assertTrue($resolver->supports($context));
        self::assertSame(1, $resolver->resolve($context)?->getId());
    }

    public function testNothingIsResolvedWithoutAnExplicitIdentifier(): void
    {
        $resolver = new ExplicitTenantResolver($this->registry);

        self::assertFalse($resolver->supports(ResolutionContext::empty()));
        self::assertNull($resolver->resolve(ResolutionContext::empty()));
    }

    /**
     * @return iterable<string, array{array<string, string>, bool, ?string}>
     */
    public static function headers(): iterable
    {
        yield 'known tenant' => [['X-Tenant-Id' => 'acme'], true, 'acme'];
        yield 'unknown tenant' => [['X-Tenant-Id' => 'nope'], true, null];
        yield 'empty header' => [['X-Tenant-Id' => ''], true, null];
        yield 'no header' => [[], false, null];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('headers')]
    public function testTheHeaderNamesTheTenant(array $headers, bool $supported, ?string $expected): void
    {
        $resolver = new HeaderTenantResolver($this->registry);
        $request = Request::create('/');
        $request->headers->add($headers);
        $context = ResolutionContext::fromRequest($request);

        self::assertSame($supported, $resolver->supports($context));
        self::assertSame($expected, $resolver->resolve($context)?->getIdentifier());
    }

    public function testTheHeaderResolverIgnoresTheConsole(): void
    {
        self::assertFalse((new HeaderTenantResolver($this->registry))->supports(ResolutionContext::empty()));
    }
}

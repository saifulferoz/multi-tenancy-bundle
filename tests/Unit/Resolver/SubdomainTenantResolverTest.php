<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Unit\Resolver;

use Feroz\MultiTenancyBundle\Resolver\SubdomainTenantResolver;
use Feroz\MultiTenancyBundle\Tenant\Registry\InMemoryTenantRegistry;
use Feroz\MultiTenancyBundle\Tenant\ResolutionContext;
use Feroz\MultiTenancyBundle\Tenant\ResolutionSource;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[CoversClass(InMemoryTenantRegistry::class)]
#[CoversClass(ResolutionContext::class)]
#[CoversClass(Tenant::class)]
#[CoversClass(SubdomainTenantResolver::class)]
final class SubdomainTenantResolverTest extends TestCase
{
    private function resolver(string $baseDomain = 'app.example.com'): SubdomainTenantResolver
    {
        return new SubdomainTenantResolver(
            new InMemoryTenantRegistry([
                new Tenant(1, 'acme'),
                new Tenant(2, 'globex'),
            ]),
            $baseDomain,
        );
    }

    private function resolveHost(string $url, string $baseDomain = 'app.example.com'): ?string
    {
        $context = ResolutionContext::fromRequest(Request::create($url));

        return $this->resolver($baseDomain)->resolve($context)?->getIdentifier();
    }

    public function testResolvesKnownSubdomain(): void
    {
        self::assertSame('acme', $this->resolveHost('https://acme.app.example.com/dashboard'));
    }

    public function testIgnoresPortWhenMatching(): void
    {
        self::assertSame('acme', $this->resolveHost('https://acme.app.example.com:8443/x'));
    }

    public function testIsCaseInsensitiveOnHost(): void
    {
        self::assertSame('acme', $this->resolveHost('https://ACME.App.Example.COM/x'));
    }

    public function testReturnsNullForUnknownTenant(): void
    {
        self::assertNull($this->resolveHost('https://nope.app.example.com/x'));
    }

    /**
     * Multi-label subdomains must not be guessed at. Treating
     * "acme.staging" as a tenant name, or naively taking the first label of a
     * staging host, resolves the wrong tenant.
     */
    #[DataProvider('nonTenantHosts')]
    public function testRefusesToGuessOnAmbiguousHosts(string $url): void
    {
        self::assertNull($this->resolveHost($url));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonTenantHosts(): iterable
    {
        yield 'staging host with extra label' => ['https://acme.staging.app.example.com/x'];
        yield 'bare base domain' => ['https://app.example.com/x'];
        yield 'unrelated domain' => ['https://acme.evil.com/x'];
        yield 'base domain as suffix of another' => ['https://acme.notapp.example.com/x'];
    }

    /**
     * Symfony's Request rejects a malformed host before the resolver sees it,
     * so this exercises the guard directly: an empty leading label must not be
     * looked up as a tenant identifier.
     */
    public function testRefusesEmptyLeadingLabel(): void
    {
        $request = Request::create('https://app.example.com/x');
        $request->headers->set('HOST', '.app.example.com');

        self::assertNull($this->resolver()->resolve(ResolutionContext::fromRequest($request)));
    }

    /**
     * A registered domain whose public suffix has two labels. Counting dots to
     * find the tenant label breaks here; stripping a configured suffix does not.
     */
    public function testHandlesMultiLabelPublicSuffix(): void
    {
        self::assertSame('acme', $this->resolveHost('https://acme.example.co.uk/x', 'example.co.uk'));
        self::assertNull($this->resolveHost('https://example.co.uk/x', 'example.co.uk'));
    }

    public function testToleratesLeadingDotInConfiguredBaseDomain(): void
    {
        self::assertSame('acme', $this->resolveHost('https://acme.app.example.com/x', '.app.example.com'));
    }

    public function testDoesNotSupportNonHttpContexts(): void
    {
        $resolver = $this->resolver();
        $context = ResolutionContext::fromIdentifier('acme', ResolutionSource::Console);

        self::assertFalse($resolver->supports($context));
        self::assertNull($resolver->resolve($context));
    }

    public function testDoesNotSupportEmptyContext(): void
    {
        $resolver = $this->resolver();

        self::assertFalse($resolver->supports(ResolutionContext::empty()));
    }
}

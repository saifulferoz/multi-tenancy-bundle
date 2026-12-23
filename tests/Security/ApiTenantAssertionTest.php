<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security;

use Feroz\MultiTenancyBundle\Exception\TenantMismatchException;
use Feroz\MultiTenancyBundle\Isolation\NullIsolationStrategy;
use Feroz\MultiTenancyBundle\Security\Api\ApiTenantAssertionListener;
use Feroz\MultiTenancyBundle\Security\Api\HeaderPolicy;
use Feroz\MultiTenancyBundle\Security\Api\TenantClaimExtractor;
use Feroz\MultiTenancyBundle\Security\TenantTokenAttributes;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use Feroz\MultiTenancyBundle\Tenant\TenantContext;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\TenantBoundToken;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * The confused-deputy gap on token-authenticated requests.
 *
 * An access token handler is handed only the raw token string, so it cannot
 * compare the token's tenant against the tenant in the URL, and Symfony has no
 * concept of a tenant to compare for it. Without this listener a token issued
 * for one tenant, presented at another tenant's host, is served as that other
 * tenant.
 */
#[CoversClass(TenantMismatchException::class)]
#[CoversClass(NullIsolationStrategy::class)]
#[CoversClass(TenantClaimExtractor::class)]
#[CoversClass(TenantTokenAttributes::class)]
#[CoversClass(Tenant::class)]
#[CoversClass(TenantContext::class)]
#[CoversClass(ApiTenantAssertionListener::class)]
final class ApiTenantAssertionTest extends TestCase
{
    private Tenant $acme;
    private Tenant $globex;
    private TenantContext $context;

    protected function setUp(): void
    {
        $this->acme = new Tenant(1, 'acme');
        $this->globex = new Tenant(2, 'globex');
        $this->context = new TenantContext(new NullIsolationStrategy());
    }

    private function tokenFor(string|int|null $tenantId): TokenInterface
    {
        $token = new UsernamePasswordToken(new InMemoryUser('alice', 'x'), 'api');

        if (null !== $tenantId) {
            $token->setAttribute(TenantTokenAttributes::TENANT_ID, $tenantId);
        }

        return $token;
    }

    private function listener(
        ?TokenInterface $token,
        HeaderPolicy $policy = HeaderPolicy::RequireMatch,
        bool $requireClaim = true,
    ): ApiTenantAssertionListener {
        $storage = new TokenStorage();

        if (null !== $token) {
            $storage->setToken($token);
        }

        return new ApiTenantAssertionListener(
            $storage,
            $this->context,
            new TenantClaimExtractor(),
            $policy,
            'X-Tenant-Id',
            $requireClaim,
        );
    }

    /**
     * @param array<string, string> $headers
     */
    private function event(array $headers = []): RequestEvent
    {
        $request = Request::create('https://api.example.com/v1/notes');

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return new RequestEvent(
            self::createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );
    }

    public function testAllowsATokenMatchingTheRequestTenant(): void
    {
        $listener = $this->listener($this->tokenFor(1));

        $this->context->runFor($this->acme, fn () => $listener->onKernelRequest($this->event()));

        $this->expectNotToPerformAssertions();
    }

    /**
     * The confused deputy: acme's token presented at globex's host.
     */
    public function testRejectsATokenIssuedForAnotherTenant(): void
    {
        $listener = $this->listener($this->tokenFor(1));

        $this->expectException(TenantMismatchException::class);

        $this->context->runFor($this->globex, fn () => $listener->onKernelRequest($this->event()));
    }

    /**
     * A token with no tenant is not "valid for every tenant".
     */
    public function testRejectsATokenWithNoTenantClaim(): void
    {
        $listener = $this->listener($this->tokenFor(null));

        $this->expectException(TenantMismatchException::class);

        $this->context->runFor($this->acme, fn () => $listener->onKernelRequest($this->event()));
    }

    public function testUnboundTokensCanBeAllowedExplicitly(): void
    {
        $listener = $this->listener($this->tokenFor(null), requireClaim: false);

        $this->context->runFor($this->acme, fn () => $listener->onKernelRequest($this->event()));

        $this->expectNotToPerformAssertions();
    }

    public function testRejectsWhenNoTenantIsResolved(): void
    {
        $listener = $this->listener($this->tokenFor(1));

        $this->expectException(TenantMismatchException::class);

        $listener->onKernelRequest($this->event());
    }

    public function testIgnoresUnauthenticatedRequests(): void
    {
        $listener = $this->listener(null);

        $this->context->runFor($this->acme, fn () => $listener->onKernelRequest($this->event()));

        $this->expectNotToPerformAssertions();
    }

    /**
     * A client-supplied header is advisory. Disagreement with the verified
     * claim is rejected rather than resolved in favour of either side.
     */
    public function testRejectsAHeaderThatDisagreesWithTheClaim(): void
    {
        $listener = $this->listener($this->tokenFor(1));

        $this->expectException(TenantMismatchException::class);

        $this->context->runFor(
            $this->acme,
            fn () => $listener->onKernelRequest($this->event(['X-Tenant-Id' => 'globex'])),
        );
    }

    public function testAcceptsAHeaderThatAgreesWithTheClaim(): void
    {
        $listener = $this->listener($this->tokenFor(1));

        $this->context->runFor(
            $this->acme,
            fn () => $listener->onKernelRequest($this->event(['X-Tenant-Id' => 'acme'])),
        );

        $this->expectNotToPerformAssertions();
    }

    public function testRejectPolicyRefusesAnyTenantHeader(): void
    {
        $listener = $this->listener($this->tokenFor(1), HeaderPolicy::Reject);

        $this->expectException(TenantMismatchException::class);

        $this->context->runFor(
            $this->acme,
            fn () => $listener->onKernelRequest($this->event(['X-Tenant-Id' => 'acme'])),
        );
    }

    public function testIgnorePolicySkipsTheHeaderEntirely(): void
    {
        $listener = $this->listener($this->tokenFor(1), HeaderPolicy::Ignore);

        $this->context->runFor(
            $this->acme,
            fn () => $listener->onKernelRequest($this->event(['X-Tenant-Id' => 'globex'])),
        );

        $this->expectNotToPerformAssertions();
    }

    /**
     * The response must not reveal whether another tenant exists, or the
     * endpoint becomes a tenant-enumeration oracle.
     */
    public function testTheRejectionMessageNamesNoTenant(): void
    {
        $listener = $this->listener($this->tokenFor(1));

        try {
            $this->context->runFor($this->globex, fn () => $listener->onKernelRequest($this->event()));
            self::fail('expected rejection');
        } catch (TenantMismatchException $e) {
            self::assertStringNotContainsString('acme', $e->getMessage());
            self::assertStringNotContainsString('globex', $e->getMessage());
        }
    }

    public function testRejectionIsForbiddenNotNotFound(): void
    {
        $listener = $this->listener($this->tokenFor(1));

        try {
            $this->context->runFor($this->globex, fn () => $listener->onKernelRequest($this->event()));
            self::fail('expected rejection');
        } catch (TenantMismatchException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
    }

    public function testSubRequestsAreIgnored(): void
    {
        $listener = $this->listener($this->tokenFor(1));

        $event = new RequestEvent(
            self::createStub(HttpKernelInterface::class),
            Request::create('https://api.example.com/v1/notes'),
            HttpKernelInterface::SUB_REQUEST,
        );

        $this->context->runFor($this->globex, fn () => $listener->onKernelRequest($event));

        $this->expectNotToPerformAssertions();
    }

    public function testATenantBoundTokenClassIsRead(): void
    {
        $listener = $this->listener(new TenantBoundToken(new InMemoryUser('alice', 'x'), 1));

        $this->expectException(TenantMismatchException::class);

        $this->context->runFor($this->globex, fn () => $listener->onKernelRequest($this->event()));
    }
}

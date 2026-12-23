<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security;

use Feroz\MultiTenancyBundle\Exception\CrossTenantTokenException;
use Feroz\MultiTenancyBundle\Isolation\NullIsolationStrategy;
use Feroz\MultiTenancyBundle\Security\TenantTokenAssertionListener;
use Feroz\MultiTenancyBundle\Security\TenantTokenAttributes;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use Feroz\MultiTenancyBundle\Tenant\TenantContext;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\TenantBoundToken;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * A session cookie issued on one tenant's host, replayed on another's.
 */
#[CoversClass(NullIsolationStrategy::class)]
#[CoversClass(TenantTokenAttributes::class)]
#[CoversClass(Tenant::class)]
#[CoversClass(TenantContext::class)]
#[CoversClass(TenantTokenAssertionListener::class)]
#[CoversClass(CrossTenantTokenException::class)]
final class SessionTokenAssertionTest extends TestCase
{
    private TenantContext $context;
    private TokenStorage $tokens;
    private RequestStack $requests;
    private Session $session;
    private TenantTokenAssertionListener $listener;

    protected function setUp(): void
    {
        $this->context = new TenantContext(new NullIsolationStrategy());
        $this->tokens = new TokenStorage();
        $this->requests = new RequestStack();
        $this->session = new Session(new MockArraySessionStorage());
        $this->session->set('cart', 'acme data');
        $this->listener = new TenantTokenAssertionListener($this->tokens, $this->context, $this->requests);
    }

    /**
     * @return iterable<string, array{TokenInterface}>
     */
    public static function acmeTokens(): iterable
    {
        $user = new InMemoryUser('alice', 'x');
        yield 'tenant-bound token class' => [new TenantBoundToken($user, 1)];

        $withAttribute = new UsernamePasswordToken($user, 'main');
        $withAttribute->setAttribute(TenantTokenAttributes::TENANT_ID, 1);
        yield 'token attribute' => [$withAttribute];
    }

    #[DataProvider('acmeTokens')]
    public function testATokenIsRejectedOnAnotherTenant(TokenInterface $token): void
    {
        $this->tokens->setToken($token);

        try {
            $this->request(new Tenant(2, 'globex'));
            self::fail('the token belongs to another tenant');
        } catch (CrossTenantTokenException $e) {
            self::assertStringNotContainsString('acme', $e->getMessageKey(), 'the response must not name a tenant');
            self::assertStringNotContainsString('globex', $e->getMessageKey());
        }

        self::assertFalse($this->session->has('cart'), 'the replayed session must be discarded');
    }

    #[DataProvider('acmeTokens')]
    public function testATokenIsAcceptedOnItsOwnTenant(TokenInterface $token): void
    {
        $this->tokens->setToken($token);

        $this->request(new Tenant(1, 'acme'));

        self::assertTrue($this->session->has('cart'));
    }

    public function testRejectionNeedsNoSession(): void
    {
        $this->tokens->setToken(new TenantBoundToken(new InMemoryUser('alice', 'x'), 1));

        $this->expectException(CrossTenantTokenException::class);

        $this->context->runFor(
            new Tenant(2, 'globex'),
            fn () => $this->listener->onKernelRequest($this->event(Request::create('/'))),
        );
    }

    /**
     * Left to the membership check and the voter, which refuse it there.
     */
    public function testAnUnboundTokenIsLeftToTheOtherChecks(): void
    {
        $this->tokens->setToken(new UsernamePasswordToken(new InMemoryUser('alice', 'x'), 'main'));

        $this->request(new Tenant(1, 'acme'));

        self::assertTrue($this->session->has('cart'));
    }

    public function testAnonymousRequestsPass(): void
    {
        $this->request(new Tenant(1, 'acme'));

        self::assertTrue($this->session->has('cart'));
    }

    public function testSubRequestsAreNotCheckedAgain(): void
    {
        $this->tokens->setToken(new TenantBoundToken(new InMemoryUser('alice', 'x'), 1));

        $this->context->runFor(new Tenant(2, 'globex'), fn () => $this->listener->onKernelRequest(
            $this->event(Request::create('/'), HttpKernelInterface::SUB_REQUEST),
        ));

        self::assertTrue($this->session->has('cart'));
    }

    private function request(Tenant $tenant): void
    {
        $request = Request::create('/');
        $request->setSession($this->session);
        $this->requests->push($request);

        $this->context->runFor($tenant, fn () => $this->listener->onKernelRequest($this->event($request)));
    }

    private function event(Request $request, int $type = HttpKernelInterface::MAIN_REQUEST): RequestEvent
    {
        return new RequestEvent(self::createStub(HttpKernelInterface::class), $request, $type);
    }
}

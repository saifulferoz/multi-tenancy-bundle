<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Unit\EventListener;

use Feroz\MultiTenancyBundle\EventListener\TenantRequestListener;
use Feroz\MultiTenancyBundle\Isolation\NullIsolationStrategy;
use Feroz\MultiTenancyBundle\Resolver\SubdomainTenantResolver;
use Feroz\MultiTenancyBundle\Resolver\TenantResolverChain;
use Feroz\MultiTenancyBundle\Tenant\Registry\InMemoryTenantRegistry;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use Feroz\MultiTenancyBundle\Tenant\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[CoversClass(NullIsolationStrategy::class)]
#[CoversClass(SubdomainTenantResolver::class)]
#[CoversClass(TenantResolverChain::class)]
#[CoversClass(InMemoryTenantRegistry::class)]
#[CoversClass(Tenant::class)]
#[CoversClass(TenantContext::class)]
#[CoversClass(TenantRequestListener::class)]
final class TenantRequestListenerTest extends TestCase
{
    private TenantContext $context;
    private TenantRequestListener $listener;

    protected function setUp(): void
    {
        $registry = new InMemoryTenantRegistry([
            new Tenant(1, 'acme'),
            new Tenant(2, 'globex'),
        ]);

        $this->context = new TenantContext(new NullIsolationStrategy());
        $this->listener = new TenantRequestListener(
            new TenantResolverChain([new SubdomainTenantResolver($registry, 'app.example.com')]),
            $this->context,
        );
    }

    private function request(string $url, int $type = HttpKernelInterface::MAIN_REQUEST): RequestEvent
    {
        return new RequestEvent(
            self::createStub(HttpKernelInterface::class),
            Request::create($url),
            $type,
        );
    }

    private function finish(RequestEvent $event, int $type = HttpKernelInterface::MAIN_REQUEST): FinishRequestEvent
    {
        return new FinishRequestEvent(
            self::createStub(HttpKernelInterface::class),
            $event->getRequest(),
            $type,
        );
    }

    /**
     * The point of the listener: after it runs, application code asking the
     * context for the tenant must get one.
     */
    public function testTenantIsReadableFromTheContextDuringTheRequest(): void
    {
        $this->listener->onKernelRequest($this->request('https://acme.app.example.com/x'));

        self::assertTrue($this->context->hasTenant());
        self::assertSame('acme', $this->context->getTenant()->getIdentifier());
    }

    public function testTenantIdentifierIsExposedAsARequestAttribute(): void
    {
        $event = $this->request('https://acme.app.example.com/x');

        $this->listener->onKernelRequest($event);

        self::assertSame('acme', $event->getRequest()->attributes->get('_tenant'));
    }

    public function testUnresolvedTenantLeavesTheContextEmpty(): void
    {
        $this->listener->onKernelRequest($this->request('https://unknown.app.example.com/x'));

        self::assertFalse($this->context->hasTenant());
    }

    /**
     * On a long-running worker the container survives between requests, so a
     * scope left open would leak the tenant into whatever is served next.
     */
    public function testScopeIsTornDownOnFinishRequest(): void
    {
        $event = $this->request('https://acme.app.example.com/x');

        $this->listener->onKernelRequest($event);
        $this->listener->onKernelFinishRequest($this->finish($event));

        self::assertFalse($this->context->hasTenant());
    }

    public function testSubRequestsAreIgnored(): void
    {
        $this->listener->onKernelRequest(
            $this->request('https://acme.app.example.com/x', HttpKernelInterface::SUB_REQUEST)
        );

        self::assertFalse($this->context->hasTenant());
    }

    /**
     * A sub-request finishing inside a main request must not tear down the
     * main request's tenant.
     */
    public function testSubRequestFinishDoesNotTearDownTheMainScope(): void
    {
        $event = $this->request('https://acme.app.example.com/x');
        $this->listener->onKernelRequest($event);

        $this->listener->onKernelFinishRequest(
            $this->finish($event, HttpKernelInterface::SUB_REQUEST)
        );

        self::assertTrue($this->context->hasTenant());
    }

    /**
     * finish_request fires even when nothing was entered; tearing down blindly
     * would pop a scope this listener never opened.
     */
    public function testFinishRequestIsSafeWhenNoTenantWasResolved(): void
    {
        $event = $this->request('https://unknown.app.example.com/x');

        $this->listener->onKernelRequest($event);
        $this->listener->onKernelFinishRequest($this->finish($event));

        self::assertFalse($this->context->hasTenant());
    }

    public function testConsecutiveRequestsDoNotLeakBetweenTenants(): void
    {
        $first = $this->request('https://acme.app.example.com/x');
        $this->listener->onKernelRequest($first);
        $this->listener->onKernelFinishRequest($this->finish($first));

        $second = $this->request('https://globex.app.example.com/x');
        $this->listener->onKernelRequest($second);

        self::assertSame('globex', $this->context->getTenant()->getIdentifier());
    }
}

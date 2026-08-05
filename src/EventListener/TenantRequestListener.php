<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\EventListener;

use Feroz\MultiTenancyBundle\Resolver\TenantResolverInterface;
use Feroz\MultiTenancyBundle\Tenant\RequestScopedTenantContextInterface;
use Feroz\MultiTenancyBundle\Tenant\ResolutionContext;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Establishes the tenant for the duration of a request.
 *
 * Registered at kernel.request priority 24: after RouterListener (32) and
 * before the firewall (8). Resolving later would leave the security layer
 * reloading a user with no tenant context, degrading every membership check to
 * identity-only - see PHASE-5-AUTH-CONTRACTS.md section 1.
 *
 * Deliberately does not consult the security token: at priority 24 no token
 * exists yet. Resolution is strictly request-derived.
 */
final class TenantRequestListener
{
    /**
     * Tracks whether this listener entered a scope, so finish_request only
     * tears down what it set up. Sub-requests are ignored on both ends.
     */
    private bool $entered = false;

    public function __construct(
        private readonly TenantResolverInterface $resolver,
        private readonly RequestScopedTenantContextInterface $tenantContext,
    ) {
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $tenant = $this->resolver->resolve(ResolutionContext::fromRequest($event->getRequest()));

        if (null === $tenant) {
            // No tenant: leave the context empty. Reads then fail closed rather
            // than running unfiltered, because getTenant() throws and the write
            // listener refuses tenant-aware entities without an active tenant.
            return;
        }

        $event->getRequest()->attributes->set('_tenant', $tenant->getIdentifier());

        $this->tenantContext->enter($tenant);
        $this->entered = true;
    }

    /**
     * Tearing down matters on long-running workers (FrankenPHP, RoadRunner),
     * where the container survives between requests and a left-open tenant
     * would leak into whatever is served next.
     */
    public function onKernelFinishRequest(FinishRequestEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->entered) {
            return;
        }

        $this->tenantContext->leave();
        $this->entered = false;
    }
}

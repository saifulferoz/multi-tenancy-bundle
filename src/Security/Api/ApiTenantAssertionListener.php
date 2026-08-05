<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Security\Api;

use Feroz\MultiTenancyBundle\Exception\TenantMismatchException;
use Feroz\MultiTenancyBundle\Tenant\TenantContextInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Closes the confused-deputy gap on token-authenticated requests.
 *
 * AccessTokenHandlerInterface::getUserBadgeFrom() is handed only the raw token
 * string - no Request, no host - so it structurally cannot compare the token's
 * tenant against the tenant in the URL. Symfony compares nothing either, having
 * no concept of a tenant. Without this listener, a token issued for tenant A
 * presented at tenant B's host is served as tenant B.
 *
 * Runs at kernel.request priority 4: after the firewall (8) authenticates,
 * before the controller. That is the first point where both the resolved tenant
 * and the token exist.
 */
final class ApiTenantAssertionListener
{
    public function __construct(
        private readonly TokenStorageInterface $tokenStorage,
        private readonly TenantContextInterface $tenantContext,
        private readonly TenantClaimExtractorInterface $extractor,
        private readonly HeaderPolicy $headerPolicy = HeaderPolicy::RequireMatch,
        private readonly string $headerName = 'X-Tenant-Id',
        private readonly bool $requireClaim = true,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $token = $this->tokenStorage->getToken();

        if (null === $token) {
            return;
        }

        $claim = $this->extractor->extract($token);

        if (null === $claim) {
            if ($this->requireClaim) {
                $this->logger?->warning('Rejecting API request: token carries no tenant claim.', [
                    'user' => $token->getUserIdentifier(),
                ]);

                // A token with no tenant is not "valid everywhere".
                throw TenantMismatchException::create();
            }

            return;
        }

        if (!$this->tenantContext->hasTenant()) {
            $this->logger?->warning('Rejecting API request: no tenant resolved for a tenant-bound token.');

            throw TenantMismatchException::create();
        }

        $active = $this->tenantContext->getTenant();

        if ((string) $claim !== (string) $active->getId()) {
            $this->logger?->critical('Rejecting API request: token tenant does not match the request tenant.', [
                'token_tenant' => (string) $claim,
                'request_tenant' => (string) $active->getId(),
                'user' => $token->getUserIdentifier(),
            ]);

            throw TenantMismatchException::create();
        }

        $this->assertHeaderAgrees($event, $active->getIdentifier());
    }

    /**
     * A client-supplied header is advisory at most. If it disagrees with the
     * verified claim that is either misconfiguration or probing, so it is
     * rejected rather than silently resolved in favour of one side.
     */
    private function assertHeaderAgrees(RequestEvent $event, string $activeIdentifier): void
    {
        if (HeaderPolicy::Ignore === $this->headerPolicy) {
            return;
        }

        $request = $event->getRequest();

        if (!$request->headers->has($this->headerName)) {
            return;
        }

        if (HeaderPolicy::Reject === $this->headerPolicy) {
            $this->logger?->warning('Rejecting API request: tenant header present under "reject" policy.');

            throw TenantMismatchException::create();
        }

        $supplied = (string) $request->headers->get($this->headerName);

        if ($supplied !== $activeIdentifier) {
            $this->logger?->critical('Rejecting API request: tenant header disagrees with the token claim.', [
                'header' => $supplied,
                'active_tenant' => $activeIdentifier,
            ]);

            throw TenantMismatchException::create();
        }
    }
}

<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Security;

use Feroz\MultiTenancyBundle\Exception\CrossTenantTokenException;
use Feroz\MultiTenancyBundle\Tenant\TenantContextInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

/**
 * Rejects a token that was issued for a different tenant.
 *
 * Defence 1 against cross-tenant session replay, and on stateless firewalls the
 * only one that runs before the controller: ContextListener - and therefore
 * refreshUser() - is not registered when a firewall is stateless.
 *
 * Runs at kernel.request priority 4: after the firewall (8) has authenticated,
 * before the controller. This is the first point where both the resolved tenant
 * and the token exist.
 */
final class TenantTokenAssertionListener
{
    public function __construct(
        private readonly TokenStorageInterface $tokenStorage,
        private readonly TenantContextInterface $tenantContext,
        private readonly RequestStack $requestStack,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $token = $this->tokenStorage->getToken();

        if (null === $token || !$this->tenantContext->hasTenant()) {
            return;
        }

        $tokenTenant = $this->extractTenantId($token);

        if (null === $tokenTenant) {
            // An unbound token cannot be checked here. It is still subject to
            // the membership check in TenantUserProvider (session firewalls)
            // and to the permission voter, both of which fail closed.
            return;
        }

        $activeTenant = $this->tenantContext->getTenant()->getId();

        if ((string) $tokenTenant === (string) $activeTenant) {
            return;
        }

        $this->logger?->critical('Cross-tenant token rejected.', [
            'token_tenant' => (string) $tokenTenant,
            'active_tenant' => (string) $activeTenant,
            'user' => $token->getUserIdentifier(),
        ]);

        // Discard the session so a replayed cookie cannot simply be retried.
        $this->invalidateSession();

        throw CrossTenantTokenException::mismatch($tokenTenant, $activeTenant);
    }

    private function extractTenantId(TokenInterface $token): string|int|null
    {
        if ($token instanceof TenantBoundTokenInterface) {
            return $token->getTenantId();
        }

        // Custom authenticators may carry the claim as a token attribute
        // instead of implementing the interface. getAttribute() throws when the
        // key is absent, so check first.
        if (!$token->hasAttribute(TenantTokenAttributes::TENANT_ID)) {
            return null;
        }

        $attribute = $token->getAttribute(TenantTokenAttributes::TENANT_ID);

        return \is_string($attribute) || \is_int($attribute) ? $attribute : null;
    }

    private function invalidateSession(): void
    {
        $request = $this->requestStack->getCurrentRequest();

        if (null !== $request && $request->hasSession(true)) {
            $request->getSession()->invalidate();
        }
    }
}

<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Security;

use Feroz\MultiTenancyBundle\Tenant\TenantContextInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Decorates the application's user provider with a tenant membership check.
 *
 * This is defence 2 against cross-tenant session replay: even if a token for
 * another tenant survives deserialization, the user is only reloaded when they
 * hold an active membership in the tenant that is currently active.
 *
 * Rejection is signalled with UserNotFoundException because that is Symfony's
 * own deauthentication path - ContextListener treats it as "user not found by
 * provider" and discards the token. A custom exception would escape as a 500.
 *
 * IMPORTANT: this runs only on session-backed firewalls. A stateless firewall
 * never registers ContextListener, so refreshUser() is never called and this
 * defence does not exist there; the API path relies on the token binding and
 * the permission voter instead.
 *
 * Not generic over the user class: the decorated provider is chosen at runtime
 * from configuration, so the concrete user type is not knowable here.
 *
 * @implements UserProviderInterface<UserInterface>
 */
final class TenantUserProvider implements UserProviderInterface
{
    /**
     * @param UserProviderInterface<UserInterface> $decorated
     */
    public function __construct(
        private readonly UserProviderInterface $decorated,
        private readonly TenantContextInterface $tenantContext,
        private readonly TenantMembershipProviderInterface $memberships,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        $this->assertMembership($user->getUserIdentifier());

        return $this->decorated->refreshUser($user);
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        $user = $this->decorated->loadUserByIdentifier($identifier);

        // Checked after loading so a caller cannot distinguish "no such user"
        // from "not a member of this tenant" by timing or by error.
        $this->assertMembership($identifier);

        return $user;
    }

    public function supportsClass(string $class): bool
    {
        return $this->decorated->supportsClass($class);
    }

    /**
     * @throws UserNotFoundException when there is no usable membership
     */
    private function assertMembership(string $userIdentifier): void
    {
        // Fail closed. Treating "no tenant" as "skip the check" would turn
        // every non-tenant route into an authentication bypass.
        if (!$this->tenantContext->hasTenant()) {
            $this->logger?->warning('Rejecting authentication: no tenant is active.', [
                'user' => $userIdentifier,
            ]);

            throw new UserNotFoundException('No tenant context.');
        }

        $tenant = $this->tenantContext->getTenant();
        $membership = $this->memberships->findMembership($userIdentifier, $tenant);

        if (null === $membership) {
            $this->logger?->warning('Rejecting authentication: no membership in the active tenant.', [
                'user' => $userIdentifier,
                'tenant' => $tenant->getIdentifier(),
            ]);

            throw new UserNotFoundException('No membership in the active tenant.');
        }

        if (!$membership->isActive()) {
            $this->logger?->warning('Rejecting authentication: membership is inactive.', [
                'user' => $userIdentifier,
                'tenant' => $tenant->getIdentifier(),
            ]);

            throw new UserNotFoundException('Membership is not active.');
        }
    }
}

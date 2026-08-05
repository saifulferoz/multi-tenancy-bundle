<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Security;

use Feroz\MultiTenancyBundle\Tenant\TenantContextInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Grants tenant-scoped permissions.
 *
 * Application code checks permissions, never role names: a tenant defines what
 * "Editor" means, so checking ROLE_EDITOR hard-codes one tenant's vocabulary.
 * Symfony's role_hierarchy cannot express this either - it is compiled into the
 * container, one hierarchy per application.
 *
 * @extends Voter<string, mixed>
 */
final class TenantPermissionVoter extends Voter
{
    public function __construct(
        private readonly TenantContextInterface $tenantContext,
        private readonly TenantMembershipProviderInterface $memberships,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        // Symfony's own ROLE_/IS_ attributes belong to other voters.
        if (str_starts_with($attribute, 'ROLE_') || str_starts_with($attribute, 'IS_')) {
            return false;
        }

        return true;
    }

    protected function voteOnAttribute(
        string $attribute,
        mixed $subject,
        TokenInterface $token,
        ?Vote $vote = null,
    ): bool {
        // Fail closed: with no tenant there is nothing to scope a permission to.
        if (!$this->tenantContext->hasTenant()) {
            $vote?->addReason('No tenant is active.');

            return false;
        }

        $tenant = $this->tenantContext->getTenant();

        // Defence in depth over the token assertion listener: on a stateless
        // firewall that listener and this voter are the only checks, so the
        // token's tenant is verified here too rather than assumed.
        if ($token instanceof TenantBoundTokenInterface) {
            $tokenTenant = $token->getTenantId();

            if (null !== $tokenTenant && (string) $tokenTenant !== (string) $tenant->getId()) {
                $this->logger?->critical('Denying permission: token belongs to another tenant.', [
                    'token_tenant' => (string) $tokenTenant,
                    'active_tenant' => (string) $tenant->getId(),
                ]);

                $vote?->addReason('Token belongs to another tenant.');

                return false;
            }
        }

        $membership = $this->memberships->findMembership($token->getUserIdentifier(), $tenant);

        if (null === $membership || !$membership->isActive()) {
            $vote?->addReason('No active membership in the current tenant.');

            return false;
        }

        // The IDOR guard: a valid permission must not be usable against another
        // tenant's object. The Doctrine filter usually prevents loading it, but
        // the two defences fail in different circumstances.
        if (!$this->subjectBelongsToTenant($subject, $tenant->getId())) {
            $this->logger?->critical('Denying permission: subject belongs to another tenant.', [
                'attribute' => $attribute,
                'active_tenant' => (string) $tenant->getId(),
                'subject' => get_debug_type($subject),
            ]);

            $vote?->addReason('Subject belongs to another tenant.');

            return false;
        }

        return $this->hasPermission($membership, $attribute);
    }

    private function subjectBelongsToTenant(mixed $subject, string|int $tenantId): bool
    {
        if (!$subject instanceof TenantOwnedInterface) {
            // Nothing to check: a non-tenant-owned subject (or none at all) is
            // governed by the permission alone.
            return true;
        }

        $owner = $subject->getTenantId();

        // An unassigned owner is not treated as "belongs to everyone".
        return null !== $owner && (string) $owner === (string) $tenantId;
    }

    private function hasPermission(TenantMembershipInterface $membership, string $attribute): bool
    {
        return \in_array($attribute, $membership->getPermissions(), true);
    }
}

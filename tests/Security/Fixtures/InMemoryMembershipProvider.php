<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security\Fixtures;

use Feroz\MultiTenancyBundle\Security\TenantMembershipInterface;
use Feroz\MultiTenancyBundle\Security\TenantMembershipProviderInterface;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

final class InMemoryMembershipProvider implements TenantMembershipProviderInterface
{
    /** @var array<string, TenantMembershipInterface> */
    private array $memberships = [];

    /**
     * @param list<TenantMembershipInterface> $memberships
     */
    public function __construct(array $memberships = [])
    {
        foreach ($memberships as $membership) {
            $this->add($membership);
        }
    }

    public function add(TenantMembershipInterface $membership): void
    {
        $this->memberships[$this->key($membership->getUserIdentifier(), $membership->getTenantId())] = $membership;
    }

    public function findMembership(string $userIdentifier, TenantInterface $tenant): ?TenantMembershipInterface
    {
        return $this->memberships[$this->key($userIdentifier, $tenant->getId())] ?? null;
    }

    private function key(string $user, string|int $tenantId): string
    {
        return $user.'@'.$tenantId;
    }
}

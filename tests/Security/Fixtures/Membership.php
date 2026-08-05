<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security\Fixtures;

use Feroz\MultiTenancyBundle\Security\TenantMembershipInterface;

final readonly class Membership implements TenantMembershipInterface
{
    /**
     * @param list<string> $roles
     * @param list<string> $permissions
     */
    public function __construct(
        private string $userIdentifier,
        private string|int $tenantId,
        private array $roles = [],
        private array $permissions = [],
        private bool $active = true,
    ) {
    }

    public function getUserIdentifier(): string
    {
        return $this->userIdentifier;
    }

    public function getTenantId(): string|int
    {
        return $this->tenantId;
    }

    public function getRoles(): array
    {
        return $this->roles;
    }

    public function getPermissions(): array
    {
        return $this->permissions;
    }

    public function isActive(): bool
    {
        return $this->active;
    }
}

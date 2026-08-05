<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Security;

/**
 * A user's relationship with one tenant.
 *
 * Authorization derives entirely from the membership, never from the user row:
 * a role granted on the user would apply in every tenant at once, which is the
 * cross-tenant escalation this bundle exists to prevent.
 */
interface TenantMembershipInterface
{
    public function getUserIdentifier(): string;

    public function getTenantId(): string|int;

    /**
     * Tenant-local role names. They are a grouping of permissions defined by
     * the tenant, not Symfony ROLE_* strings: "Editor" may mean different
     * things in different tenants.
     *
     * @return list<string>
     */
    public function getRoles(): array;

    /**
     * Effective permissions, already flattened from the roles above.
     *
     * @return list<string>
     */
    public function getPermissions(): array;

    public function isActive(): bool;
}

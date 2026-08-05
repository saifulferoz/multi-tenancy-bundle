<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tenant;

use Feroz\MultiTenancyBundle\Exception\NoTenantResolvedException;

interface TenantContextInterface
{
    /**
     * @throws NoTenantResolvedException when no tenant is active
     */
    public function getTenant(): TenantInterface;

    public function hasTenant(): bool;

    /**
     * Prefer getTenant() and handle the exception. Reaching for this and writing
     * `?->getId()` yields a null tenant id and an unfiltered query, which is the
     * failure this bundle exists to prevent.
     */
    public function getTenantOrNull(): ?TenantInterface;

    /**
     * Runs $fn with $tenant active, restoring the previous tenant afterwards
     * even if $fn throws.
     *
     * @template T
     *
     * @param callable():T $fn
     *
     * @return T
     */
    public function runFor(TenantInterface $tenant, callable $fn): mixed;
}

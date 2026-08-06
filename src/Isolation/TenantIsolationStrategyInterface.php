<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Isolation;

use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

/**
 * Implementations are @internal to the bundle's public API: activate() and
 * deactivate() must only ever be called by TenantContext, which owns the
 * EntityManager clearing that makes a switch safe. Calling these directly
 * swaps the data source while leaving the identity map populated, which leaks
 * one tenant's entities into another - see TenantContext.
 */
interface TenantIsolationStrategyInterface
{
    public function activate(TenantInterface $tenant): void;

    public function deactivate(): void;
}

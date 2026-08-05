<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Isolation;

use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

/**
 * No-op strategy for tests and for applications that only need tenant context
 * (e.g. cache prefixing) without data isolation.
 */
final class NullIsolationStrategy implements TenantIsolationStrategyInterface
{
    public function activate(TenantInterface $tenant): void
    {
    }

    public function deactivate(): void
    {
    }
}

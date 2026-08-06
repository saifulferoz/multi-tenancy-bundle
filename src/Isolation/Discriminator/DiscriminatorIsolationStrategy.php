<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Isolation\Discriminator;

use Doctrine\ORM\EntityManagerInterface;
use Feroz\MultiTenancyBundle\Doctrine\TenantFilterInitializer;
use Feroz\MultiTenancyBundle\Isolation\TenantIsolationStrategyInterface;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

/**
 * Enables a Doctrine SQL filter bound to the active tenant.
 *
 * Read-side only, and SQL-level only: any path answered from the identity map
 * issues no SQL and is therefore unfiltered. TenantContext::runFor() clears the
 * EntityManager around every switch for exactly this reason.
 *
 * @internal call via TenantContext::runFor(), never directly
 */
final class DiscriminatorIsolationStrategy implements TenantIsolationStrategyInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly string $filterName = 'tenant',
        private readonly string $parameterName = 'tenant_id',
        // Not used directly: injecting it guarantees the filter's metadata
        // registry is installed before this strategy can enable the filter.
        // The initializer also listens on kernel.request and console.command,
        // but neither fires in a functional test or a data fixture.
        ?TenantFilterInitializer $filterInitializer = null,
    ) {
        $filterInitializer?->install();
    }

    public function activate(TenantInterface $tenant): void
    {
        $this->entityManager
            ->getFilters()
            ->enable($this->filterName)
            ->setParameter($this->parameterName, $tenant->getId());
    }

    public function deactivate(): void
    {
        $filters = $this->entityManager->getFilters();

        if ($filters->isEnabled($this->filterName)) {
            $filters->disable($this->filterName);
        }
    }
}

<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Isolation;

use Doctrine\ORM\EntityManagerInterface;
use Feroz\MultiTenancyBundle\Doctrine\Filter\AbstractTenantFilter;
use Feroz\MultiTenancyBundle\Doctrine\TenantFilterInitializer;
use Feroz\MultiTenancyBundle\Tenant\SharedOwner;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

/**
 * Binds the Doctrine filter to a tenant, and keeps it on when there is none.
 *
 * The filter is never left disabled. A disabled filter reads every tenant's
 * rows; an enabled filter with no tenant refuses the query.
 *
 * @internal
 */
final readonly class TenantFilterActivator
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private string $filterName = 'tenant',
        private string $parameterName = 'tenant_id',
        // Injected so the filter's metadata registry is installed before the
        // filter can be enabled, including where no request or console event
        // fires: functional tests, fixtures, workers between messages.
        ?TenantFilterInitializer $filterInitializer = null,
        private ?SharedOwner $sharedOwner = null,
    ) {
        $filterInitializer?->install();
    }

    public function bind(TenantInterface $tenant): void
    {
        // Looked up first: if it fails, the filter must not be left half bound.
        $sharedOwnerId = $this->sharedOwner?->findId();

        $filter = $this->entityManager
            ->getFilters()
            ->enable($this->filterName)
            ->setParameter($this->parameterName, $tenant->getId());

        // A parameter, not a property of the filter: Doctrine caches the SQL of
        // a query per set of filter parameters.
        if (null !== $sharedOwnerId) {
            $filter->setParameter(AbstractTenantFilter::SHARED_OWNER_PARAMETER, $sharedOwnerId);
        }
    }

    /**
     * Doctrine offers no way to remove a parameter, but disabling a filter
     * discards the instance, so enabling it again yields one with no tenant.
     */
    public function unbind(): void
    {
        $filters = $this->entityManager->getFilters();

        if ($filters->isEnabled($this->filterName)) {
            $filters->disable($this->filterName);
        }

        $filters->enable($this->filterName);
    }
}

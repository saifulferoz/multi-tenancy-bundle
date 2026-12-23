<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Doctrine;

use Doctrine\Bundle\DoctrineBundle\ManagerConfigurator;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Turns the tenant filter on the moment the EntityManager is created.
 *
 * Code can reach the EntityManager before anything asks for the tenant context.
 * If the filter were enabled only on the first switch, those reads would return
 * every tenant's rows.
 *
 * @internal
 */
final readonly class TenantEntityManagerConfigurator
{
    public function __construct(
        private ManagerConfigurator $decorated,
        private TenantFilterInitializer $filterInitializer,
        private string $filterName,
    ) {
    }

    public function configure(EntityManagerInterface $entityManager): void
    {
        $this->decorated->configure($entityManager);
        $this->filterInitializer->install();
        $entityManager->getFilters()->enable($this->filterName);
    }
}

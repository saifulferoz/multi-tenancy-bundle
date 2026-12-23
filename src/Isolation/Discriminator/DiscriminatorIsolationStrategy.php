<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Isolation\Discriminator;

use Doctrine\ORM\EntityManagerInterface;
use Feroz\MultiTenancyBundle\Doctrine\TenantFilterInitializer;
use Feroz\MultiTenancyBundle\Isolation\TenantFilterActivator;
use Feroz\MultiTenancyBundle\Isolation\TenantIsolationStrategyInterface;
use Feroz\MultiTenancyBundle\Tenant\SharedOwner;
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
final readonly class DiscriminatorIsolationStrategy implements TenantIsolationStrategyInterface
{
    private TenantFilterActivator $filter;

    public function __construct(
        EntityManagerInterface $entityManager,
        string $filterName = 'tenant',
        string $parameterName = 'tenant_id',
        ?TenantFilterInitializer $filterInitializer = null,
        ?SharedOwner $sharedOwner = null,
    ) {
        $this->filter = new TenantFilterActivator($entityManager, $filterName, $parameterName, $filterInitializer, $sharedOwner);
    }

    public function activate(TenantInterface $tenant): void
    {
        $this->filter->bind($tenant);
    }

    public function deactivate(): void
    {
        $this->filter->unbind();
    }
}

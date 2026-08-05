<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Clean;

use Doctrine\ORM\Mapping as ORM;
use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantAware;

/**
 * A correctly modelled tenant-aware entity: uniqueness scoped to the tenant,
 * no association reaching out of its scope.
 */
#[ORM\Entity]
#[ORM\Table(name: 'clean_entity')]
#[ORM\UniqueConstraint(name: 'uniq_clean_tenant_ref', columns: ['tenant_id', 'reference'])]
#[TenantAware]
class CleanTenantEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    public int $id = 0;

    #[ORM\Column(name: 'tenant_id', type: 'integer', nullable: true)]
    public ?int $tenantId = null;

    #[ORM\Column(type: 'string')]
    public string $reference = '';
}

<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Audit;

use Doctrine\ORM\Mapping as ORM;
use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantAware;

/**
 * The classic mistake: UNIQUE(slug) on a tenant-aware entity. Correct for every
 * query, and fine until a second tenant picks a slug the first already used.
 */
#[ORM\Entity]
#[ORM\Table(name: 'audit_unique_slug')]
#[TenantAware]
class GloballyUniqueSlug
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    public int $id = 0;

    #[ORM\Column(name: 'tenant_id', type: 'integer', nullable: true)]
    public ?int $tenantId = null;

    #[ORM\Column(type: 'string', unique: true)]
    public string $slug = '';
}

<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Audit;

use Doctrine\ORM\Mapping as ORM;
use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantAware;

/**
 * The corrected form: uniqueness scoped to the tenant.
 */
#[ORM\Entity]
#[ORM\Table(name: 'audit_composite_slug')]
#[ORM\UniqueConstraint(name: 'uniq_tenant_slug', columns: ['tenant_id', 'slug'])]
#[TenantAware]
class CompositeUniqueSlug
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    public int $id = 0;

    #[ORM\Column(name: 'tenant_id', type: 'integer', nullable: true)]
    public ?int $tenantId = null;

    #[ORM\Column(type: 'string')]
    public string $slug = '';
}

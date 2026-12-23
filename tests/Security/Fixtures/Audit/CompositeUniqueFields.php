<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Audit;

use Doctrine\ORM\Mapping as ORM;
use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantAware;

/**
 * Correct, and declared by property name rather than column name.
 */
#[ORM\Entity]
#[ORM\Table(name: 'audit_composite_fields')]
#[ORM\UniqueConstraint(name: 'uniq_tenant_code', fields: ['tenantId', 'code'])]
#[TenantAware]
class CompositeUniqueFields
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    public int $id = 0;

    #[ORM\Column(name: 'tenant_id', type: 'integer', nullable: true)]
    public ?int $tenantId = null;

    #[ORM\Column(type: 'string')]
    public string $code = '';
}

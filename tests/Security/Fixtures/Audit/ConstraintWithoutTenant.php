<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Audit;

use Doctrine\ORM\Mapping as ORM;
use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantAware;

/**
 * Two faults: the tenant column itself is unique, which is allowed but odd, and
 * a named constraint leaves the tenant out.
 */
#[ORM\Entity]
#[ORM\Table(name: 'audit_named_constraint')]
#[ORM\UniqueConstraint(name: 'uniq_code', columns: ['code'])]
#[TenantAware]
class ConstraintWithoutTenant
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    public int $id = 0;

    #[ORM\Column(name: 'tenant_id', type: 'integer', nullable: true, unique: true)]
    public ?int $tenantId = null;

    #[ORM\Column(type: 'string')]
    public string $code = '';

    #[ORM\ManyToOne(targetEntity: SharedLookup::class)]
    public ?SharedLookup $lookup = null;

    #[ORM\ManyToOne(targetEntity: CompositeUniqueSlug::class)]
    public ?CompositeUniqueSlug $sibling = null;

    #[ORM\ManyToOne(targetEntity: Unmarked::class)]
    public ?Unmarked $unmarked = null;
}

<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Audit;

use Doctrine\ORM\Mapping as ORM;
use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantShared;

/**
 * "Global" data holding a reference to one tenant's row - so it is not global
 * at all, and is reachable from every other tenant.
 */
#[ORM\Entity]
#[ORM\Table(name: 'audit_shared_leak')]
#[TenantShared]
class SharedPointingAtTenantData
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    public int $id = 0;

    #[ORM\ManyToOne(targetEntity: CompositeUniqueSlug::class)]
    #[ORM\JoinColumn(name: 'owned_id', referencedColumnName: 'id', nullable: true)]
    public ?CompositeUniqueSlug $owned = null;
}

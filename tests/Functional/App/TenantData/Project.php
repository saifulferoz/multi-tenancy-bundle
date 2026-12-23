<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Functional\App\TenantData;

use Doctrine\ORM\Mapping as ORM;
use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantAware;

/**
 * Tenant-aware with no tenant column: the database itself is the boundary.
 */
#[ORM\Entity]
#[ORM\Table(name: 'project')]
#[TenantAware]
class Project
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    public ?int $id = null;

    public function __construct(
        #[ORM\Column(type: 'string')]
        public string $name,
    ) {
    }
}

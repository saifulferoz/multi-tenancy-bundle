<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Functional\App\TenantData;

use Doctrine\ORM\Mapping as ORM;
use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantAware;
use Feroz\MultiTenancyBundle\Doctrine\TenantOwnedTrait;
use Feroz\MultiTenancyBundle\Security\TenantOwnedInterface;

/**
 * Tenant-aware with a tenant column, as the discriminator strategy needs.
 */
#[ORM\Entity]
#[ORM\Table(name: 'invoice')]
#[TenantAware]
class Invoice implements TenantOwnedInterface
{
    use TenantOwnedTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    public ?int $id = null;

    public function __construct(
        #[ORM\Column(type: 'string')]
        public string $title,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Functional\App\TenantData;

use Doctrine\ORM\Mapping as ORM;
use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantAware;

/**
 * Every tenant reads the shared owner's templates next to its own.
 */
#[ORM\Entity]
#[ORM\Table(name: 'template')]
#[TenantAware(readShared: true)]
class Template
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    public ?int $id = null;

    #[ORM\Column(name: 'tenant_id', type: 'integer', nullable: true)]
    public ?int $tenantId = null;

    public function __construct(
        #[ORM\Column(type: 'string')]
        public string $title,
    ) {
    }
}

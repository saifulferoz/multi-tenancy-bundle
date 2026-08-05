<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security\Fixtures;

use Doctrine\ORM\Mapping as ORM;
use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantAware;

#[ORM\Entity]
#[ORM\Table(name: 'note')]
#[TenantAware]
class Note
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    public int $id;

    #[ORM\Column(name: 'tenant_id', type: 'integer', nullable: true)]
    public ?int $tenantId = null;

    #[ORM\Column(type: 'string')]
    public string $body = '';
}

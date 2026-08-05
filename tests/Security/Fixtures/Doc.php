<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security\Fixtures;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'doc')]
class Doc
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    public int $id;

    #[ORM\Column(name: 'tenant_id', type: 'integer')]
    public int $tenantId;

    #[ORM\Column(type: 'string')]
    public string $title;
}

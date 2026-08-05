<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Audit;

use Doctrine\ORM\Mapping as ORM;
use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantShared;

#[ORM\Entity]
#[ORM\Table(name: 'audit_shared_lookup')]
#[TenantShared]
class SharedLookup
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    public int $id = 0;

    #[ORM\Column(type: 'string')]
    public string $label = '';
}

<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security\Fixtures;

use Doctrine\ORM\Mapping as ORM;
use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantShared;

/**
 * Global reference data: readable and writable regardless of active tenant.
 */
#[ORM\Entity]
#[ORM\Table(name: 'currency')]
#[TenantShared]
class Currency
{
    #[ORM\Id]
    #[ORM\Column(type: 'string')]
    public string $code = '';

    #[ORM\Column(type: 'string')]
    public string $label = '';
}

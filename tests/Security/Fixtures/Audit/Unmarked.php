<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Audit;

use Doctrine\ORM\Mapping as ORM;

/**
 * Says nothing about tenancy.
 */
#[ORM\Entity]
#[ORM\Table(name: 'audit_unmarked')]
class Unmarked
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    public int $id = 0;
}

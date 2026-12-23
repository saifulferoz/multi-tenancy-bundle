<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Warning;

use Doctrine\ORM\Mapping as ORM;
use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantAware;
use Feroz\MultiTenancyBundle\Doctrine\TenantOwnedTrait;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Currency;

/**
 * Correct, but worth a look: tenant data pointing at shared data.
 */
#[ORM\Entity]
#[ORM\Table(name: 'warning_invoice')]
#[TenantAware]
class InvoiceWithCurrency
{
    use TenantOwnedTrait;

    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    public int $id = 0;

    #[ORM\ManyToOne(targetEntity: Currency::class)]
    #[ORM\JoinColumn(referencedColumnName: 'code')]
    public ?Currency $currency = null;
}

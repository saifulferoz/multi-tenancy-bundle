<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security\Fixtures;

use Doctrine\ORM\Mapping as ORM;
use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantAware;
use Feroz\MultiTenancyBundle\Doctrine\TenantOwnedTrait;
use Feroz\MultiTenancyBundle\Security\TenantOwnedInterface;

/**
 * The whole per-entity cost of tenancy: one attribute, one interface, one trait.
 */
#[ORM\Entity]
#[ORM\Table(name: 'trait_note')]
#[TenantAware]
class TraitBackedNote implements TenantOwnedInterface
{
    use TenantOwnedTrait;

    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    public int $id = 0;

    #[ORM\Column(type: 'string')]
    public string $body = '';

    /**
     * The trait keeps $tenantId protected on purpose: it is assigned by
     * TenantWriteListener, not by application code. Tests that need to forge a
     * foreign-tenant row reach it through here rather than the trait exposing
     * a public setter nobody should call.
     */
    public function setTenantIdForTest(?int $tenantId): void
    {
        $this->tenantId = $tenantId;
    }
}

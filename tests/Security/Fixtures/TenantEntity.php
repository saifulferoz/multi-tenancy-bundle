<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security\Fixtures;

use Doctrine\ORM\Mapping as ORM;
use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantShared;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

/**
 * The tenant entity is #[TenantShared] by necessity: it is looked up before a
 * tenant is known, so filtering it by tenant would be circular.
 */
#[ORM\Entity]
#[ORM\Table(name: 'tenant')]
#[TenantShared]
class TenantEntity implements TenantInterface
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    public int $id = 0;

    #[ORM\Column(type: 'string', unique: true)]
    public string $identifier = '';

    #[ORM\Column(type: 'boolean')]
    public bool $active = true;

    public function getId(): string|int
    {
        return $this->id;
    }

    public function getIdentifier(): string
    {
        return $this->identifier;
    }

    public function isActive(): bool
    {
        return $this->active;
    }
}

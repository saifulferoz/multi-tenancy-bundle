<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Functional\App\Central;

use Doctrine\ORM\Mapping as ORM;
use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantShared;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

#[ORM\Entity]
#[ORM\Table(name: 'organisation')]
#[TenantShared]
class Organisation implements TenantInterface
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    public int $id;

    #[ORM\Column(type: 'string', unique: true)]
    public string $identifier;

    #[ORM\Column(type: 'boolean')]
    public bool $active = true;

    public function __construct(int $id, string $identifier)
    {
        $this->id = $id;
        $this->identifier = $identifier;
    }

    public function getId(): int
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

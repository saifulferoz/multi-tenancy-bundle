<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Unit\DependencyInjection\Fixtures;

use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantAware;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

#[TenantAware]
final class TenantAwareTenant implements TenantInterface
{
    public function getId(): int
    {
        return 1;
    }

    public function getIdentifier(): string
    {
        return 'acme';
    }

    public function isActive(): bool
    {
        return true;
    }
}

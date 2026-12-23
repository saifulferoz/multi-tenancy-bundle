<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Exception;

use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

final class InactiveTenantException extends \RuntimeException implements MultiTenancyExceptionInterface
{
    public static function forTenant(TenantInterface $tenant): self
    {
        return new self(\sprintf('Tenant "%s" is not active.', $tenant->getIdentifier()));
    }
}

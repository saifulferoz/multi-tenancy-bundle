<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Exception;

use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

final class InvalidTenantRegistryException extends \LogicException implements MultiTenancyExceptionInterface
{
    public static function notATenant(string $configured, string $actual): self
    {
        return new self(\sprintf(
            'Tenant entity "%s" must implement %s; got "%s".',
            $configured,
            TenantInterface::class,
            $actual,
        ));
    }

    public static function notTenantShared(string $className): self
    {
        return new self(\sprintf(
            'Tenant entity "%s" must be #[TenantShared]. It is looked up before a tenant is known, '
            .'so filtering it by tenant would be circular and would resolve nothing.',
            $className,
        ));
    }
}

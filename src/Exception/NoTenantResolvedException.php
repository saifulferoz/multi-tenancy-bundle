<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Exception;

final class NoTenantResolvedException extends \RuntimeException implements MultiTenancyExceptionInterface
{
    public static function create(): self
    {
        return new self(
            'No tenant is currently active. Data access without a tenant would be unfiltered; '
            .'use TenantContext::hasTenant() to branch, or runFor() to establish one.'
        );
    }

    public static function forEntity(string $className): self
    {
        return new self(\sprintf(
            'Refusing to read tenant-aware entity "%s" with no active tenant: the query would not '
            .'be limited to one tenant. Establish one with TenantContext::runFor().',
            $className,
        ));
    }
}

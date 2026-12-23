<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Exception;

use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

/**
 * A tenant's database could not be reached.
 *
 * Maps to 503, and must never fall back to the default connection: falling back
 * on a transient outage turns a brief failure into cross-tenant writes.
 */
final class TenantDatabaseUnreachableException extends \RuntimeException implements MultiTenancyExceptionInterface
{
    public static function forTenant(TenantInterface $tenant, \Throwable $previous): self
    {
        return new self(
            \sprintf('Database for tenant "%s" is unreachable.', $tenant->getIdentifier()),
            previous: $previous,
        );
    }
}

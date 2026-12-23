<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Exception;

/**
 * A flush carried an entity belonging to a tenant other than the active one.
 *
 * Always a bug or an attack: log at critical. Left unchecked this writes one
 * tenant's data into another's scope.
 */
final class CrossTenantWriteException extends \RuntimeException implements MultiTenancyExceptionInterface
{
    public static function forEntity(
        string $className,
        string|int $entityTenant,
        string|int $activeTenant,
    ): self {
        return new self(\sprintf(
            'Refusing to flush "%s" owned by tenant "%s" while tenant "%s" is active.',
            $className,
            $entityTenant,
            $activeTenant,
        ));
    }

    public static function withoutActiveTenant(string $className): self
    {
        return new self(\sprintf(
            'Refusing to flush tenant-aware entity "%s" with no active tenant: its tenant field '
            .'cannot be assigned or verified.',
            $className,
        ));
    }
}

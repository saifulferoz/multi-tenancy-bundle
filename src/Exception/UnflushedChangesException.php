<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Exception;

/**
 * Switching tenants clears the EntityManager. Clearing a dirty UnitOfWork
 * discards pending writes with no diagnostic, so we fail loudly instead.
 */
final class UnflushedChangesException extends \LogicException implements MultiTenancyExceptionInterface
{
    public static function onTenantSwitch(int $count): self
    {
        return new self(\sprintf(
            'Refusing to switch tenant with %d unflushed change(s) pending: switching clears the '
            .'EntityManager, which would discard them silently. Flush or clear before switching.',
            $count,
        ));
    }
}

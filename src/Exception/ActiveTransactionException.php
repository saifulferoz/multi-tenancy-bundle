<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Exception;

/**
 * A tenant switch was attempted while a transaction was open.
 *
 * DBAL's Connection::close() nulls the driver connection and resets the
 * transaction nesting level to zero without warning, so an in-flight
 * transaction is discarded silently and its writes are lost. Refusing the
 * switch is the only safe response.
 */
final class ActiveTransactionException extends \LogicException implements MultiTenancyExceptionInterface
{
    public static function onSwitch(): self
    {
        return new self(
            'Refusing to switch tenant while a transaction is active: closing the connection would '
            .'discard the transaction and its writes with no error. Commit or roll back first.'
        );
    }

}

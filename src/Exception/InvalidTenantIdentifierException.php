<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Exception;

final class InvalidTenantIdentifierException extends \InvalidArgumentException implements MultiTenancyExceptionInterface
{
    public static function forIdentifier(string $identifier): self
    {
        // The identifier is echoed back deliberately truncated: it may be
        // attacker-controlled and reaches logs.
        return new self(\sprintf(
            'Invalid tenant identifier "%s": expected a DNS-safe slug matching %s.',
            substr($identifier, 0, 64),
            '^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$',
        ));
    }
}

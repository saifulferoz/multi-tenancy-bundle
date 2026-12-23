<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Exception;

use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * A token issued for one tenant was presented to another.
 *
 * An attack indicator rather than a user error: log at critical. Extends
 * AuthenticationException so Symfony's own handling turns it into a 401 and
 * discards the session, rather than surfacing a 500.
 */
final class CrossTenantTokenException extends AuthenticationException implements MultiTenancyExceptionInterface
{
    public static function mismatch(string|int $tokenTenant, string|int $activeTenant): self
    {
        $exception = new self(\sprintf(
            'Token was issued for tenant "%s" but tenant "%s" is active.',
            $tokenTenant,
            $activeTenant,
        ));

        return $exception;
    }

    public function getMessageKey(): string
    {
        // Deliberately generic: the response must not disclose which tenants
        // are involved, or whether the other tenant exists at all.
        return 'Authentication is not valid for this tenant.';
    }
}

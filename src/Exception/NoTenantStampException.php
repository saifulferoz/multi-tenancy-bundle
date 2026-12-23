<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Exception;

/**
 * A message arrived at a consumer without a tenant stamp.
 *
 * Fatal by default. A handler running under "whatever tenant the worker last
 * touched" is the failure this middleware exists to prevent, so an unstamped
 * message is refused rather than handled in an arbitrary scope.
 */
final class NoTenantStampException extends \RuntimeException implements MultiTenancyExceptionInterface
{
    public static function forMessage(string $messageClass): self
    {
        return new self(\sprintf(
            'Message "%s" arrived with no tenant stamp, so it cannot be handled in a known tenant '
            .'scope. It was most likely dispatched before the tenant middleware was enabled, or from '
            .'a context with no active tenant. Set multi_tenancy.messenger.require_stamp to false to '
            .'allow such messages to run without a tenant.',
            $messageClass,
        ));
    }
}

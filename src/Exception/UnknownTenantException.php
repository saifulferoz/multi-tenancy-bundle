<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Exception;

final class UnknownTenantException extends \RuntimeException implements MultiTenancyExceptionInterface
{
    public static function forIdentifier(string $identifier): self
    {
        return new self(\sprintf(
            'Tenant "%s" is not in the registry. It may have been removed after the message was '
            .'dispatched.',
            substr($identifier, 0, 64),
        ));
    }

    public static function forSharedOwner(string $identifier): self
    {
        return new self(\sprintf(
            'Tenant "%s", set as multi_tenancy.shared_owner, is not in the registry. Create it, or '
            .'leave shared_owner empty if tenants share no rows.',
            substr($identifier, 0, 64),
        ));
    }
}

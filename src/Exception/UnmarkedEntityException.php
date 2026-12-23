<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Exception;

final class UnmarkedEntityException extends \LogicException implements MultiTenancyExceptionInterface
{
    public static function forClass(string $className): self
    {
        return new self(\sprintf(
            'Entity "%s" is neither #[TenantAware] nor #[TenantShared]. An unmarked entity would be '
            .'readable by every tenant. Mark it, or set unmarked_entities: allow to opt out.',
            $className,
        ));
    }

    public static function conflictingAttributes(string $className): self
    {
        return new self(\sprintf(
            'Entity "%s" is both #[TenantAware] and #[TenantShared]; these are mutually exclusive.',
            $className,
        ));
    }
}

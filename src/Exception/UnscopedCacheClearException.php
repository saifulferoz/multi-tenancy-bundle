<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Exception;

use Symfony\Component\Cache\Adapter\AdapterInterface;

/**
 * clear() was called on a tenant-aware pool wrapping a backend that cannot
 * clear by prefix, so the call would empty every tenant's cache.
 */
final class UnscopedCacheClearException extends \LogicException implements MultiTenancyExceptionInterface
{
    public static function forPool(string $poolClass): self
    {
        return new self(\sprintf(
            'Refusing to clear the cache: "%s" is a plain PSR-6 pool, so clear() cannot be limited '
            .'to the active tenant and would wipe every tenant\'s entries. Wrap a %s (Symfony\'s '
            .'adapters implement it) or delete keys explicitly.',
            $poolClass,
            AdapterInterface::class,
        ));
    }
}

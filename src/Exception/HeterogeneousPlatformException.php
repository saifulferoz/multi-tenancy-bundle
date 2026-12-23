<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Exception;

/**
 * Tenants are spread across database platforms that generate different SQL.
 *
 * DBAL caches the platform on the Connection the first time it is asked, and
 * close() does not invalidate it - so every tenant after the first gets SQL
 * built for the *first* tenant's platform.
 *
 * That is not a loud failure. A probe confirmed SQLite silently accepts MySQL's
 * backtick quoting, so the mismatch surfaces as subtly wrong behaviour rather
 * than a syntax error.
 */
final class HeterogeneousPlatformException extends \LogicException implements MultiTenancyExceptionInterface
{
    public static function between(
        string $expectedPlatform,
        string $actualPlatform,
        string $tenantIdentifier,
    ): self {
        return new self(\sprintf(
            'Tenant "%s" resolves to database platform %s, but the connection already generates SQL '
            .'for %s. DBAL caches the platform on first use and never re-derives it, so every query '
            .'for this tenant would be built for the wrong platform - silently, since quoting '
            .'differences are often accepted by the other engine. Keep all tenants on one platform, '
            .'or give each platform its own EntityManager.',
            $tenantIdentifier,
            self::shortName($actualPlatform),
            self::shortName($expectedPlatform),
        ));
    }

    private static function shortName(string $class): string
    {
        $position = strrpos($class, '\\');

        return false === $position ? $class : substr($class, $position + 1);
    }
}

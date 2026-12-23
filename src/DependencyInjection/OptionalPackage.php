<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

/**
 * Turns "class not found" deep in a build into the command that fixes it.
 *
 * @internal
 */
final class OptionalPackage
{
    /**
     * @param string $interface one the package provides
     *
     * @throws InvalidConfigurationException when the package is not installed
     */
    public static function require(string $option, string $package, string $interface): void
    {
        if (!interface_exists($interface)) {
            throw new InvalidConfigurationException(\sprintf(
                '%s requires %s. Run: composer require %s',
                $option,
                $package,
                $package,
            ));
        }
    }
}

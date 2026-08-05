<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Isolation\Database;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;

/**
 * Installs TenantSwitchingDriver over the application's configured driver.
 *
 * DoctrineBundle builds the driver from a class name rather than a service, so
 * it cannot be decorated through DI. Middleware is the supported seam: it is
 * handed the real driver and returns a wrapper.
 *
 * Holds the wrapper so the isolation strategy can reach it - wrap() is called
 * by DBAL during connection construction, long after the container is built.
 */
final class TenantSwitchingMiddleware implements Middleware
{
    private ?TenantSwitchingDriver $driver = null;

    /**
     * @param positive-int $maxConnections
     */
    public function __construct(
        private readonly TenantDsnResolver $dsnResolver,
        private readonly int $maxConnections = 5,
    ) {
    }

    public function wrap(Driver $driver): Driver
    {
        return $this->driver = new TenantSwitchingDriver(
            $driver,
            $this->dsnResolver,
            $this->maxConnections,
        );
    }

    /**
     * @throws \LogicException when DBAL has not yet built the connection
     */
    public function getDriver(): TenantSwitchingDriver
    {
        return $this->driver ?? throw new \LogicException(
            'The tenant switching driver is not installed yet. It is created when DBAL builds the '
            .'connection; resolve the connection before switching tenants.'
        );
    }

    public function isInstalled(): bool
    {
        return null !== $this->driver;
    }
}

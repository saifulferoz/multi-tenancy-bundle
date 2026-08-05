<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Isolation\Database;

use Doctrine\DBAL\Connection;
use Feroz\MultiTenancyBundle\Exception\ActiveTransactionException;
use Feroz\MultiTenancyBundle\Isolation\TenantIsolationStrategyInterface;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

/**
 * Gives each tenant its own database.
 *
 * Does not clear the EntityManager: TenantContext::runFor() owns that, so the
 * ordering lives in one place. Note that clearing is not optional here either -
 * a probe showed a correctly swapped connection still serving another tenant's
 * row from the identity map, and flushing such an entity wrote it into the
 * wrong database.
 *
 * @internal call via TenantContext::runFor(), never directly
 */
final class MultiDatabaseIsolationStrategy implements TenantIsolationStrategyInterface
{
    /**
     * The driver is reached through the middleware rather than injected: DBAL
     * builds it while constructing the connection, which happens after the
     * container is compiled.
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly TenantSwitchingMiddleware $middleware,
    ) {
    }

    public function activate(TenantInterface $tenant): void
    {
        $this->switch($tenant);
    }

    public function deactivate(): void
    {
        $this->switch(null);
    }

    private function switch(?TenantInterface $tenant): void
    {
        // Touch the connection so DBAL builds the driver through the
        // middleware before we ask for it.
        $this->connection->getDatabasePlatform();

        $driver = $this->middleware->getDriver();

        if ($driver->getActiveTenant() === $tenant) {
            return;
        }

        // DBAL's close() nulls the driver connection and resets the transaction
        // nesting level to zero without raising anything, so an open
        // transaction would be discarded along with its writes.
        if ($this->connection->isTransactionActive()) {
            throw ActiveTransactionException::onSwitch();
        }

        $driver->switchTo($tenant);

        // Forces DBAL to ask the driver for a connection again; the driver
        // returns the pooled handle for this tenant.
        $this->connection->close();
    }
}

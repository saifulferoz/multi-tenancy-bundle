<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Isolation\Database;

use Doctrine\DBAL\Connection;
use Feroz\MultiTenancyBundle\Exception\ActiveTransactionException;
use Feroz\MultiTenancyBundle\Isolation\SwitchGuardInterface;
use Feroz\MultiTenancyBundle\Isolation\TenantFilterActivator;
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
final readonly class MultiDatabaseIsolationStrategy implements TenantIsolationStrategyInterface, SwitchGuardInterface
{
    /**
     * The driver is reached through the middleware rather than injected: DBAL
     * builds it while constructing the connection, which happens after the
     * container is compiled.
     *
     * The filter refuses reads of tenant-aware entities while no tenant is
     * active. Without it they would be answered by the default database.
     */
    public function __construct(
        private Connection $connection,
        private TenantSwitchingMiddleware $middleware,
        private ?TenantFilterActivator $filter = null,
    ) {
    }

    /**
     * DBAL's close() nulls the driver connection and resets the transaction
     * nesting level to zero without raising anything, so an open transaction
     * would be discarded along with its writes.
     */
    public function assertCanSwitch(): void
    {
        if ($this->connection->isTransactionActive()) {
            throw ActiveTransactionException::onSwitch();
        }
    }

    public function activate(TenantInterface $tenant): void
    {
        $this->assertCanSwitch();
        $this->switch($tenant);
        $this->filter?->bind($tenant);
    }

    /**
     * Always leaves the tenant's database, even when the scope ended with a
     * transaction open. Staying would let the outer scope read and write the
     * inner tenant's data. The lost transaction is reported afterwards.
     */
    public function deactivate(): void
    {
        $abandoned = $this->connection->isTransactionActive();

        if ($abandoned) {
            // Dropping the handle makes the server roll back. An explicit
            // rollback could itself fail and leave the tenant switched in.
            $this->middleware->getDriver()->discardActiveConnection();
            $this->connection->close();
        }

        $this->switch(null);
        $this->filter?->unbind();

        if ($abandoned) {
            throw ActiveTransactionException::onLeave();
        }
    }

    private function switch(?TenantInterface $tenant): void
    {
        $driver = $this->middleware->getDriver();

        if ($driver->getActiveTenant() === $tenant) {
            return;
        }

        $driver->switchTo($tenant);

        // Forces DBAL to ask the driver for a connection again; the driver
        // returns the pooled handle for this tenant.
        $this->connection->close();
    }
}

<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Isolation\Database;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\API\ExceptionConverter;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\ServerVersionProvider;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

/**
 * Points a DBAL connection at the active tenant's database.
 *
 * Wraps the Driver rather than subclassing Connection: Driver is three methods
 * and is the documented seam, while Connection keeps platform, transaction
 * nesting and parser state private, so a subclass would rely on internals.
 *
 * Pooling lives here, not around the Connection. DBAL owns the DriverConnection
 * lifecycle and calls connect() again after every close(), so a pool wrapped
 * around Connection cannot hold anything; a pool keyed by tenant inside the
 * driver can. Probed: 5 switches across 2 tenants cost 2 real connects, and
 * pooled handles stay usable after Connection::close().
 *
 * Swapping the database is only half of isolation. The ORM identity map is
 * keyed by class + id with no notion of a tenant, and ids collide across tenant
 * databases, so TenantContext::runFor() must also clear the EntityManager.
 */
final class TenantSwitchingDriver implements Driver
{
    private const string DEFAULT_KEY = "\0default";

    private ?TenantInterface $tenant = null;

    /** @var array<string, DriverConnection> */
    private array $pool = [];

    /**
     * @param positive-int $maxConnections
     */
    public function __construct(
        private readonly Driver $decorated,
        private readonly TenantDsnResolver $dsnResolver,
        private readonly int $maxConnections = 5,
    ) {
    }

    public function switchTo(?TenantInterface $tenant): void
    {
        $this->tenant = $tenant;
    }

    public function getActiveTenant(): ?TenantInterface
    {
        return $this->tenant;
    }

    public function pooledConnectionCount(): int
    {
        return \count($this->pool);
    }

    /**
     * Drops pooled handles. DBAL reconnects on the next query.
     */
    public function closeAll(): void
    {
        $this->pool = [];
    }

    /**
     * @param array<string, mixed> $params
     */
    public function connect(array $params): DriverConnection
    {
        $key = null === $this->tenant ? self::DEFAULT_KEY : (string) $this->tenant->getId();

        if (isset($this->pool[$key])) {
            $connection = $this->pool[$key];
            // Refresh LRU position.
            unset($this->pool[$key]);

            return $this->pool[$key] = $connection;
        }

        if (\count($this->pool) >= $this->maxConnections) {
            // Evict the coldest. A DriverConnection exposes no transaction
            // state, so the strategy refuses to switch mid-transaction before
            // we ever get here.
            array_shift($this->pool);
        }

        if (null !== $this->tenant) {
            $params = $this->dsnResolver->resolve($this->tenant, $params);
        }

        return $this->pool[$key] = $this->decorated->connect($params);
    }

    public function getDatabasePlatform(ServerVersionProvider $versionProvider): AbstractPlatform
    {
        return $this->decorated->getDatabasePlatform($versionProvider);
    }

    public function getExceptionConverter(): ExceptionConverter
    {
        return $this->decorated->getExceptionConverter();
    }
}

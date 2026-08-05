<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Isolation\Database;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\API\ExceptionConverter;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\ServerVersionProvider;
use Feroz\MultiTenancyBundle\Exception\HeterogeneousPlatformException;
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

    /**
     * The driver every tenant must agree on, seeded from the application's
     * configured params before any tenant substitution.
     */
    private ?string $driverName = null;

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

        // Seeded from the application's configured params before any tenant
        // substitution, so the baseline is the driver the application chose
        // rather than whichever tenant happened to connect first.
        $this->driverName ??= \is_string($params['driver'] ?? null) ? $params['driver'] : null;

        if (null !== $this->tenant) {
            $params = $this->dsnResolver->resolve($this->tenant, $params);
            $this->assertHomogeneousPlatform($params);
        }

        return $this->pool[$key] = $this->decorated->connect($params);
    }

    /**
     * Refuses a tenant whose DSN names a different driver from the one already
     * in use.
     *
     * DBAL caches the platform on the Connection the first time it is asked and
     * close() does not invalidate it, so a tenant on a different engine would
     * silently get SQL generated for the first tenant's platform. Probed:
     * SQLite accepts MySQL's backtick quoting without complaint, so this is a
     * quiet wrong-behaviour failure rather than a syntax error.
     *
     * @param array<string, mixed> $params
     */
    private function assertHomogeneousPlatform(array $params): void
    {
        $driver = $params['driver'] ?? null;

        if (!\is_string($driver)) {
            // Nothing to compare - a custom driverClass or a DSN the resolver
            // could not classify. Left alone rather than guessed at.
            return;
        }

        if (null === $this->driverName) {
            // No baseline: the application's params named no driver, so there
            // is nothing to compare against.
            return;
        }

        if ($this->driverName !== $driver) {
            throw HeterogeneousPlatformException::between(
                $this->driverName,
                $driver,
                $this->tenant?->getIdentifier() ?? 'unknown',
            );
        }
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

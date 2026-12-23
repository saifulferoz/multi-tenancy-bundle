<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManager;
use Feroz\MultiTenancyBundle\Exception\ActiveTransactionException;
use Feroz\MultiTenancyBundle\Exception\InvalidTenantIdentifierException;
use Feroz\MultiTenancyBundle\Exception\TenantDatabaseUnreachableException;
use Feroz\MultiTenancyBundle\Isolation\Database\MultiDatabaseIsolationStrategy;
use Feroz\MultiTenancyBundle\Isolation\Database\TenantDsnResolver;
use Feroz\MultiTenancyBundle\Isolation\Database\TenantSwitchingDriver;
use Feroz\MultiTenancyBundle\Isolation\Database\TenantSwitchingMiddleware;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use Feroz\MultiTenancyBundle\Tenant\TenantContext;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Every tenant's database names its owner, so a query answered by the wrong
 * pooled handle is visible.
 */
#[CoversClass(InvalidTenantIdentifierException::class)]
#[CoversClass(TenantDatabaseUnreachableException::class)]
#[CoversClass(ActiveTransactionException::class)]
#[CoversClass(TenantDsnResolver::class)]
#[CoversClass(TenantSwitchingMiddleware::class)]
#[CoversClass(Tenant::class)]
#[CoversClass(TenantSwitchingDriver::class)]
#[CoversClass(MultiDatabaseIsolationStrategy::class)]
#[CoversClass(TenantContext::class)]
final class TenantConnectionPoolTest extends TestCase
{
    private const int TENANTS = 6;

    private string $dir;
    private Connection $connection;
    private TenantContext $context;
    private TenantSwitchingDriver $driver;
    private MultiDatabaseIsolationStrategy $strategy;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mt-pool-'.bin2hex(random_bytes(6));
        mkdir($this->dir);

        foreach (['default', ...array_map(static fn (int $id): string => 't'.$id, range(1, self::TENANTS))] as $name) {
            $seed = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->dir.'/'.$name.'.sqlite']);
            $seed->executeStatement('CREATE TABLE owner (name TEXT NOT NULL)');
            $seed->insert('owner', ['name' => $name]);
            $seed->close();
        }

        $params = ['driver' => 'pdo_sqlite', 'path' => $this->dir.'/default.sqlite'];
        $middleware = new TenantSwitchingMiddleware(
            new TenantDsnResolver('sqlite:///'.$this->dir.'/'.TenantDsnResolver::PLACEHOLDER.'.sqlite'),
            maxConnections: 3,
        );
        $driver = $middleware->wrap(DriverManager::getConnection($params)->getDriver());
        self::assertInstanceOf(TenantSwitchingDriver::class, $driver);
        $this->driver = $driver;

        $config = OrmConfigFactory::create([__DIR__.'/Fixtures']);
        $this->connection = new Connection($params, $driver, $config);
        $this->strategy = new MultiDatabaseIsolationStrategy($this->connection, $middleware);
        $this->context = new TenantContext(
            $this->strategy,
            new EntityManager($this->connection, $config),
        );
    }

    protected function tearDown(): void
    {
        $this->driver->closeAll();
        (new Filesystem())->remove($this->dir);
    }

    /**
     * Integer tenant ids become integer array keys, which some array functions
     * renumber. A renumbered pool hands one tenant another tenant's connection.
     */
    public function testEvictionNeverHandsATenantAnotherTenantsConnection(): void
    {
        foreach ([1, 2, 3, 4, 1, 2, 5, 6, 3, 1, 2] as $id) {
            self::assertSame('t'.$id, $this->ownerFor($id));
        }

        self::assertSame(3, $this->driver->pooledConnectionCount());
    }

    /**
     * close() is how applications recover from "server has gone away". Handing
     * the same dead handle back would make the failure permanent.
     */
    public function testClosingTheConnectionInsideATenantReallyReconnects(): void
    {
        $this->context->runFor(self::tenant(1), function (): void {
            $before = $this->connection->getNativeConnection();
            $this->connection->close();

            self::assertNotSame($before, $this->connection->getNativeConnection());
            self::assertSame('t1', $this->connection->fetchOne('SELECT name FROM owner'));
        });
    }

    /**
     * A scope that ends with a transaction still open cannot keep it, and must
     * not leave the outer scope connected to the inner tenant's database.
     */
    public function testAnAbandonedTransactionDoesNotLeaveTheOuterScopeOnTheInnerDatabase(): void
    {
        $this->context->runFor(self::tenant(1), function (): void {
            try {
                $this->context->runFor(self::tenant(2), function (): void {
                    $this->connection->beginTransaction();
                    $this->connection->insert('owner', ['name' => 'uncommitted']);
                });
                self::fail('discarding the open transaction must be reported');
            } catch (ActiveTransactionException $e) {
                self::assertStringContainsString('rolled back', $e->getMessage());
            }

            self::assertSame('t1', $this->context->getTenant()->getIdentifier());
            self::assertSame('t1', $this->connection->fetchOne('SELECT name FROM owner'));
        });

        self::assertSame(['t2'], $this->context->runFor(
            self::tenant(2),
            fn (): array => $this->connection->fetchFirstColumn('SELECT name FROM owner'),
        ));
    }

    public function testLeavingARequestScopeWithAnOpenTransactionStillLeavesTheTenant(): void
    {
        $this->context->enter(self::tenant(1));
        $this->connection->beginTransaction();

        try {
            $this->context->leave();
            self::fail('discarding the open transaction must be reported');
        } catch (ActiveTransactionException) {
        }

        self::assertFalse($this->context->hasTenant());
        self::assertSame('default', $this->connection->fetchOne('SELECT name FROM owner'));
    }

    private function ownerFor(int $id): mixed
    {
        return $this->context->runFor(
            self::tenant($id),
            fn (): mixed => $this->connection->fetchOne('SELECT name FROM owner'),
        );
    }

    private static function tenant(int $id): Tenant
    {
        return new Tenant($id, 't'.$id);
    }

    /**
     * Never the default database instead: a brief outage would turn into
     * writes in the wrong place.
     */
    public function testAnUnreachableTenantDatabaseIsReportedAsSuch(): void
    {
        mkdir($this->dir.'/missing.sqlite');

        $this->expectException(TenantDatabaseUnreachableException::class);
        $this->expectExceptionMessage('"missing"');

        $this->context->runFor(
            new Tenant(9, 'missing'),
            fn (): mixed => $this->connection->fetchOne('SELECT name FROM owner'),
        );
    }

    public function testQueryErrorsKeepTheirDoctrineType(): void
    {
        $this->expectException(TableNotFoundException::class);

        $this->context->runFor(self::tenant(1), fn (): mixed => $this->connection->fetchOne('SELECT 1 FROM nope'));
    }

    public function testEndingAScopeThatNeverBeganChangesNothing(): void
    {
        $before = $this->connection->getNativeConnection();

        $this->strategy->deactivate();

        self::assertSame($before, $this->connection->getNativeConnection());
    }

    public function testADriverThatWasNeverInstalledIsReported(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('not installed yet');

        (new TenantSwitchingMiddleware(new TenantDsnResolver('sqlite:///x/%identifier%')))->getDriver();
    }

    /**
     * The registry is not the only source of tenants, so the resolver checks
     * again before the name reaches a DSN.
     */
    public function testAnUnsafeIdentifierNeverReachesTheDsn(): void
    {
        $tenant = self::createStub(TenantInterface::class);
        $tenant->method('getIdentifier')->willReturn("acme\n");

        $this->expectException(InvalidTenantIdentifierException::class);

        (new TenantDsnResolver('sqlite:///x/%identifier%'))->resolve($tenant);
    }
}

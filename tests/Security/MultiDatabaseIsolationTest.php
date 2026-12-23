<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Feroz\MultiTenancyBundle\Exception\ActiveTransactionException;
use Feroz\MultiTenancyBundle\Isolation\Database\MultiDatabaseIsolationStrategy;
use Feroz\MultiTenancyBundle\Isolation\Database\TenantDsnResolver;
use Feroz\MultiTenancyBundle\Isolation\Database\TenantSwitchingDriver;
use Feroz\MultiTenancyBundle\Isolation\Database\TenantSwitchingMiddleware;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use Feroz\MultiTenancyBundle\Tenant\TenantContext;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Note;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Two real, separate SQLite databases holding rows with COLLIDING ids. That
 * collision is the whole hazard: the ORM identity map is keyed by class + id
 * with no notion of a tenant, so a correct connection swap alone does not
 * isolate anything.
 */
#[CoversClass(ActiveTransactionException::class)]
#[CoversClass(TenantDsnResolver::class)]
#[CoversClass(TenantSwitchingMiddleware::class)]
#[CoversClass(Tenant::class)]
#[CoversClass(TenantContext::class)]
#[CoversClass(MultiDatabaseIsolationStrategy::class)]
#[CoversClass(TenantSwitchingDriver::class)]
final class MultiDatabaseIsolationTest extends TestCase
{
    private string $dir;
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private TenantSwitchingDriver $driver;
    private TenantContext $context;

    private Tenant $acme;
    private Tenant $globex;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mt-multidb-'.bin2hex(random_bytes(4));
        @mkdir($this->dir);

        $this->acme = new Tenant(1, 'acme');
        $this->globex = new Tenant(2, 'globex');

        foreach (['acme' => 'ACME-CONFIDENTIAL', 'globex' => 'GLOBEX-CONFIDENTIAL'] as $slug => $body) {
            $seed = DriverManager::getConnection([
                'driver' => 'pdo_sqlite',
                'path' => $this->dir.'/'.$slug.'.sqlite',
            ]);
            $seed->executeStatement(
                'CREATE TABLE note (id INTEGER PRIMARY KEY, tenant_id INTEGER, body TEXT NOT NULL)'
            );
            // Same id in both databases.
            $seed->executeStatement(\sprintf("INSERT INTO note VALUES (1, %d, '%s')", 'acme' === $slug ? 1 : 2, $body));
            $seed->close();
        }

        $config = OrmConfigFactory::create([__DIR__.'/Fixtures']);

        $defaultParams = ['driver' => 'pdo_sqlite', 'path' => $this->dir.'/acme.sqlite'];
        $base = DriverManager::getConnection($defaultParams);

        $middleware = new TenantSwitchingMiddleware(
            new TenantDsnResolver('sqlite://'.$this->dir.'/'.TenantDsnResolver::PLACEHOLDER.'.sqlite'),
            maxConnections: 5,
        );
        $wrapped = $middleware->wrap($base->getDriver());
        \assert($wrapped instanceof TenantSwitchingDriver);
        $this->driver = $wrapped;

        $this->connection = new Connection($defaultParams, $this->driver, $config);
        $this->entityManager = new EntityManager($this->connection, $config);

        $this->context = new TenantContext(
            new MultiDatabaseIsolationStrategy($this->connection, $middleware),
            $this->entityManager,
        );
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testEachTenantReadsItsOwnDatabase(): void
    {
        $acme = $this->context->runFor($this->acme, fn (): ?string => $this->entityManager
            ->find(Note::class, 1)?->body);

        $globex = $this->context->runFor($this->globex, fn (): ?string => $this->entityManager
            ->find(Note::class, 1)?->body);

        self::assertSame('ACME-CONFIDENTIAL', $acme);
        self::assertSame('GLOBEX-CONFIDENTIAL', $globex);
    }

    /**
     * The read half of the probed failure: with the connection correctly
     * pointed at tenant B, find() still answered from the identity map.
     */
    public function testIdentityMapDoesNotLeakAcrossDatabases(): void
    {
        $this->context->runFor($this->acme, function (): void {
            self::assertSame('ACME-CONFIDENTIAL', $this->entityManager->find(Note::class, 1)?->body);
        });

        $this->context->runFor($this->globex, function (): void {
            self::assertSame(
                'GLOBEX-CONFIDENTIAL',
                $this->entityManager->find(Note::class, 1)?->body,
                'row id=1 must come from globex, not from the identity map',
            );
        });
    }

    /**
     * The write half, and the worse one: an entity loaded under one tenant and
     * flushed after a switch previously wrote into the other tenant's database,
     * leaving the original untouched.
     */
    public function testWritesCannotCrossDatabases(): void
    {
        $this->context->runFor($this->acme, function (): void {
            $note = $this->entityManager->find(Note::class, 1);
            self::assertNotNull($note);
            $note->body = 'EDITED-BY-ACME';
            $this->entityManager->flush();
        });

        $globexBody = $this->context->runFor($this->globex, fn (): ?string => $this->entityManager
            ->find(Note::class, 1)?->body);

        self::assertSame('GLOBEX-CONFIDENTIAL', $globexBody, "acme's write must not reach globex");

        $acmeBody = $this->context->runFor($this->acme, fn (): ?string => $this->entityManager
            ->find(Note::class, 1)?->body);

        self::assertSame('EDITED-BY-ACME', $acmeBody, "acme's write must reach acme");
    }

    public function testNestedScopesRestoreTheOuterDatabase(): void
    {
        $this->context->runFor($this->acme, function (): void {
            $this->context->runFor($this->globex, function (): void {
                self::assertSame('GLOBEX-CONFIDENTIAL', $this->entityManager->find(Note::class, 1)?->body);
            });

            self::assertSame(
                'ACME-CONFIDENTIAL',
                $this->entityManager->find(Note::class, 1)?->body,
                'the outer tenant database must be restored',
            );
        });
    }

    /**
     * DBAL discards an open transaction on close() and resets the nesting level
     * without raising anything, so the switch must refuse.
     */
    public function testSwitchingMidTransactionIsRefused(): void
    {
        $this->expectException(ActiveTransactionException::class);

        $this->context->runFor($this->acme, function (): void {
            $this->connection->beginTransaction();

            $this->context->runFor($this->globex, static fn () => null);
        });
    }

    public function testUncommittedWorkSurvivesARefusedSwitch(): void
    {
        $this->context->runFor($this->acme, function (): void {
            $this->connection->beginTransaction();
            $this->connection->executeStatement("INSERT INTO note VALUES (99, 1, 'in-flight')");

            try {
                $this->context->runFor($this->globex, static fn () => null);
            } catch (ActiveTransactionException) {
                // expected
            }

            self::assertTrue($this->connection->isTransactionActive(), 'the transaction must still be open');

            $this->connection->commit();
        });

        $count = $this->context->runFor($this->acme, fn (): mixed => $this->connection
            ->fetchOne('SELECT COUNT(*) FROM note WHERE id = 99'));

        self::assertSame(1, $count, 'the in-flight write must not have been discarded');
    }

    /**
     * DBAL calls connect() again after every close(), so pooling has to live
     * inside the driver for repeat switches to reuse a handle.
     */
    public function testConnectionsArePooledAcrossRepeatedSwitches(): void
    {
        foreach ([$this->acme, $this->globex, $this->acme, $this->globex] as $tenant) {
            $this->context->runFor($tenant, fn (): mixed => $this->connection->fetchOne('SELECT 1'));
        }

        self::assertLessThanOrEqual(
            3,
            $this->driver->pooledConnectionCount(),
            'repeat switches must reuse pooled handles rather than accumulate them',
        );
    }

    public function testPoolIsBounded(): void
    {
        $driver = new TenantSwitchingDriver(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])->getDriver(),
            new TenantDsnResolver('sqlite://'.$this->dir.'/'.TenantDsnResolver::PLACEHOLDER.'.sqlite'),
            maxConnections: 2,
        );

        $connection = new Connection(['driver' => 'pdo_sqlite', 'memory' => true], $driver);

        foreach (['acme', 'globex', 'acme', 'globex'] as $i => $slug) {
            $driver->switchTo(new Tenant($i + 1, $slug));
            $connection->close();
            $connection->fetchOne('SELECT 1');
        }

        self::assertLessThanOrEqual(2, $driver->pooledConnectionCount());
    }
}

<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Feroz\MultiTenancyBundle\Exception\HeterogeneousPlatformException;
use Feroz\MultiTenancyBundle\Isolation\Database\TenantDsnResolver;
use Feroz\MultiTenancyBundle\Isolation\Database\TenantSwitchingDriver;
use Feroz\MultiTenancyBundle\Isolation\Database\TenantSwitchingMiddleware;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * DBAL caches the platform on the Connection the first time it is asked, and
 * close() does not invalidate it. A tenant on a different engine therefore gets
 * SQL generated for the *first* connection's platform.
 *
 * That is a quiet failure, not a loud one: SQLite accepts MySQL's backtick
 * quoting without complaint, so the mismatch shows up as subtly wrong behaviour
 * rather than a syntax error.
 */
#[CoversClass(TenantDsnResolver::class)]
#[CoversClass(TenantSwitchingMiddleware::class)]
#[CoversClass(Tenant::class)]
#[CoversClass(TenantSwitchingDriver::class)]
#[CoversClass(HeterogeneousPlatformException::class)]
final class HeterogeneousPlatformTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mt-platform-'.bin2hex(random_bytes(4));
        @mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    private function driverFor(string $dsnTemplate): TenantSwitchingDriver
    {
        $base = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        $wrapped = (new TenantSwitchingMiddleware(new TenantDsnResolver($dsnTemplate)))
            ->wrap($base->getDriver());

        self::assertInstanceOf(TenantSwitchingDriver::class, $wrapped);

        return $wrapped;
    }

    private function connectionFor(TenantSwitchingDriver $driver): Connection
    {
        return new Connection(['driver' => 'pdo_sqlite', 'memory' => true], $driver);
    }

    /**
     * DBAL reaches the driver through several layers, so PHPStan cannot see
     * that the guard throws from inside executeQuery(). Catching Throwable and
     * asserting the type keeps the check honest without suppressing the rule.
     */
    private function messageFromRejectedQuery(Connection $connection): string
    {
        try {
            $connection->executeQuery('SELECT 1');
        } catch (\Throwable $e) {
            self::assertInstanceOf(HeterogeneousPlatformException::class, $e);

            return $e->getMessage();
        }

        self::fail('expected the query to be rejected');
    }

    /**
     * The platform DBAL cached for the first connection is the one every later
     * query is built for, so a tenant on another engine must be refused.
     */
    public function testATenantOnADifferentDriverIsRejected(): void
    {
        $driver = $this->driverFor('mysql://user:pass@localhost/tenant_%identifier%');
        $connection = $this->connectionFor($driver);

        // Seeds the baseline from the default (sqlite) connection.
        $connection->executeQuery('SELECT 1');

        $driver->switchTo(new Tenant(1, 'acme'));
        $connection->close();

        $this->expectException(HeterogeneousPlatformException::class);

        $connection->executeQuery('SELECT 1');
    }

    public function testTheExceptionNamesTheTenantAndBothPlatforms(): void
    {
        $driver = $this->driverFor('mysql://user:pass@localhost/tenant_%identifier%');
        $connection = $this->connectionFor($driver);
        $connection->executeQuery('SELECT 1');

        $driver->switchTo(new Tenant(1, 'acme'));
        $connection->close();

        $message = $this->messageFromRejectedQuery($connection);

        self::assertStringContainsString('acme', $message);
        self::assertStringContainsString('pdo_sqlite', $message);
        self::assertStringContainsString('pdo_mysql', $message);
    }

    /**
     * The message has to say what to do, since the fix is architectural rather
     * than a config tweak.
     */
    public function testTheExceptionExplainsWhyTheMismatchMatters(): void
    {
        $driver = $this->driverFor('mysql://user:pass@localhost/tenant_%identifier%');
        $connection = $this->connectionFor($driver);
        $connection->executeQuery('SELECT 1');

        $driver->switchTo(new Tenant(1, 'acme'));
        $connection->close();

        $message = $this->messageFromRejectedQuery($connection);

        self::assertStringContainsString('caches the platform', $message);
        self::assertStringContainsString('EntityManager', $message);
    }

    /**
     * Tenants all on the same engine are the supported case and must not be
     * disturbed by the guard.
     */
    public function testTenantsOnTheSameDriverAreAccepted(): void
    {
        $driver = $this->driverFor('sqlite://'.$this->dir.'/'.TenantDsnResolver::PLACEHOLDER.'.sqlite');
        $connection = $this->connectionFor($driver);
        $connection->executeQuery('SELECT 1');

        foreach (['acme', 'globex', 'initech'] as $index => $slug) {
            $driver->switchTo(new Tenant($index + 1, $slug));
            $connection->close();

            self::assertSame(1, $connection->fetchOne('SELECT 1'));
        }
    }

    /**
     * The baseline comes from the application's configured connection, not from
     * whichever tenant happens to connect first - otherwise a mismatched tenant
     * would be accepted purely by winning the race.
     */
    public function testTheBaselineIsTheDefaultConnectionNotTheFirstTenant(): void
    {
        $driver = $this->driverFor('mysql://user:pass@localhost/tenant_%identifier%');
        $connection = $this->connectionFor($driver);

        // No default query first: the tenant connects before anything else.
        $driver->switchTo(new Tenant(1, 'acme'));

        $this->expectException(HeterogeneousPlatformException::class);

        $connection->executeQuery('SELECT 1');
    }

    /**
     * With a driver named on one side only there is nothing to compare, and
     * refusing would break applications that configure a custom driver class.
     */
    public function testAnUnnamedDriverIsNotRejected(): void
    {
        $unnamedDefault = $this->driverFor('sqlite:///'.$this->dir.'/'.TenantDsnResolver::PLACEHOLDER.'.sqlite');
        $unnamedDefault->switchTo(new Tenant(1, 'acme'));
        self::assertSame(1, (new Connection([], $unnamedDefault))->fetchOne('SELECT 1'));

        $unnamedAnywhere = $this->driverFor('//localhost/'.TenantDsnResolver::PLACEHOLDER);
        $unnamedAnywhere->switchTo(new Tenant(1, 'acme'));
        self::assertSame(1, (new Connection([], $unnamedAnywhere))->fetchOne('SELECT 1'));
    }
}

<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\ORMSetup;
use Feroz\MultiTenancyBundle\Exception\UnflushedChangesException;
use Feroz\MultiTenancyBundle\Isolation\NullIsolationStrategy;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use Feroz\MultiTenancyBundle\Tenant\TenantContext;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Doc;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\TenantFilter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A tenant switch clears the EntityManager. Clearing a dirty UnitOfWork
 * discards pending writes with no diagnostic, so the switch must refuse
 * instead - losing a caller's writes silently is worse than an exception.
 */
#[CoversClass(TenantContext::class)]
final class UnflushedChangesTest extends TestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $config = ORMSetup::createAttributeMetadataConfiguration(
            [__DIR__.'/Fixtures'],
            isDevMode: true,
        );
        $config->addFilter('tenant', TenantFilter::class);

        if (\PHP_VERSION_ID >= 80400) {
            $config->enableNativeLazyObjects(true);
        }

        $connection = DriverManager::getConnection(
            ['driver' => 'pdo_sqlite', 'memory' => true],
            $config,
        );

        $this->entityManager = new EntityManager($connection, $config);

        $connection->executeStatement(
            'CREATE TABLE doc (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, title TEXT NOT NULL)'
        );
    }

    private function context(): TenantContext
    {
        return new TenantContext(new NullIsolationStrategy(), $this->entityManager);
    }

    public function testSwitchIsRefusedWhilePersistedEntitiesAreUnflushed(): void
    {
        $doc = new Doc();
        $doc->id = 10;
        $doc->tenantId = 1;
        $doc->title = 'pending';

        $this->entityManager->persist($doc);

        $this->expectException(UnflushedChangesException::class);

        $this->context()->runFor(new Tenant(2, 'globex'), static fn () => null);
    }

    public function testPendingWriteIsNotSilentlyDiscarded(): void
    {
        $doc = new Doc();
        $doc->id = 11;
        $doc->tenantId = 1;
        $doc->title = 'must survive';

        $this->entityManager->persist($doc);

        try {
            $this->context()->runFor(new Tenant(2, 'globex'), static fn () => null);
        } catch (UnflushedChangesException) {
            // expected
        }

        // The refusal happens before any clear(), so the caller can still flush.
        $this->entityManager->flush();

        $count = $this->entityManager->getConnection()
            ->fetchOne('SELECT COUNT(*) FROM doc WHERE id = 11');

        self::assertSame(1, (int) $count, 'the pending write must still be flushable');
    }

    public function testSwitchIsAllowedOnACleanUnitOfWork(): void
    {
        $result = $this->context()->runFor(new Tenant(2, 'globex'), static fn (): string => 'ok');

        self::assertSame('ok', $result);
    }
}

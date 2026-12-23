<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security;

use Feroz\MultiTenancyBundle\Exception\UnflushedChangesException;
use Feroz\MultiTenancyBundle\Isolation\NullIsolationStrategy;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use Feroz\MultiTenancyBundle\Tenant\TenantContext;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Doc;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * A tenant switch clears the EntityManager. Clearing a dirty UnitOfWork
 * discards pending writes with no diagnostic, so the switch must refuse
 * instead - losing a caller's writes silently is worse than an exception.
 */
#[CoversClass(UnflushedChangesException::class)]
#[CoversClass(NullIsolationStrategy::class)]
#[CoversClass(Tenant::class)]
#[CoversClass(TenantContext::class)]
final class UnflushedChangesTest extends DoctrineTestCase
{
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

        self::assertSame(1, $count, 'the pending write must still be flushable');
    }

    public function testSwitchIsAllowedOnACleanUnitOfWork(): void
    {
        $result = $this->context()->runFor(new Tenant(2, 'globex'), static fn (): string => 'ok');

        self::assertSame('ok', $result);
    }
}

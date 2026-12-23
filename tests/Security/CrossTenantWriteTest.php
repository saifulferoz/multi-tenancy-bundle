<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security;

use Doctrine\ORM\Events;
use Feroz\MultiTenancyBundle\Doctrine\EventListener\TenantWriteListener;
use Feroz\MultiTenancyBundle\Doctrine\TenantMetadataRegistry;
use Feroz\MultiTenancyBundle\Exception\CrossTenantWriteException;
use Feroz\MultiTenancyBundle\Isolation\Discriminator\DiscriminatorIsolationStrategy;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use Feroz\MultiTenancyBundle\Tenant\TenantContext;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Currency;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Note;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\TenantFilter;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Write-side enforcement. The SQL filter is read-side only, so without these
 * checks an entity belonging to one tenant can be inserted, updated or deleted
 * while another tenant is active.
 */
#[CoversClass(CrossTenantWriteException::class)]
#[CoversClass(DiscriminatorIsolationStrategy::class)]
#[CoversClass(Tenant::class)]
#[CoversClass(TenantContext::class)]
#[CoversClass(TenantWriteListener::class)]
#[CoversClass(TenantMetadataRegistry::class)]
final class CrossTenantWriteTest extends DoctrineTestCase
{
    private TenantContext $context;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = new TenantContext(
            new DiscriminatorIsolationStrategy($this->entityManager, 'tenant', TenantFilter::PARAMETER),
            $this->entityManager,
        );

        $listener = new TenantWriteListener($this->context, new TenantMetadataRegistry());

        $this->entityManager->getEventManager()->addEventListener([Events::onFlush], $listener);
    }

    private function note(int $id, ?int $tenantId, string $body = 'x'): Note
    {
        $note = new Note();
        $note->id = $id;
        $note->tenantId = $tenantId;
        $note->body = $body;

        return $note;
    }

    public function testTenantIdIsAssignedOnInsertWhenUnset(): void
    {
        $this->context->runFor(new Tenant(1, 'acme'), function (): void {
            $this->entityManager->persist($this->note(1, null));
            $this->entityManager->flush();
        });

        $stored = $this->entityManager->getConnection()
            ->fetchOne('SELECT tenant_id FROM note WHERE id = 1');

        self::assertSame(1, $stored);
    }

    public function testInsertCarryingAForeignTenantIdIsRejected(): void
    {
        $this->expectException(CrossTenantWriteException::class);

        $this->context->runFor(new Tenant(1, 'acme'), function (): void {
            // Explicitly claims tenant 2 while tenant 1 is active.
            $this->entityManager->persist($this->note(2, 2));
            $this->entityManager->flush();
        });
    }

    /**
     * The case a prePersist-only implementation misses: the entity already
     * exists, so no insert occurs, but the UPDATE would still be written under
     * the wrong tenant.
     */
    public function testUpdateOfAnotherTenantsEntityIsRejected(): void
    {
        $this->entityManager->getConnection()
            ->executeStatement("INSERT INTO note VALUES (3, 2, 'owned by tenant 2')");

        $this->expectException(CrossTenantWriteException::class);

        $this->context->runFor(new Tenant(1, 'acme'), function (): void {
            // Bypass the read filter to obtain the foreign entity, mimicking a
            // stale identity map or a native-SQL-sourced object.
            $this->entityManager->getFilters()->disable('tenant');
            $note = $this->entityManager->find(Note::class, 3);
            $this->entityManager->getFilters()->enable('tenant')
                ->setParameter(TenantFilter::PARAMETER, 1);

            self::assertNotNull($note);
            $note->body = 'mutated by tenant 1';

            $this->entityManager->flush();
        });
    }

    public function testDeletionOfAnotherTenantsEntityIsRejected(): void
    {
        $this->entityManager->getConnection()
            ->executeStatement("INSERT INTO note VALUES (4, 2, 'owned by tenant 2')");

        $this->expectException(CrossTenantWriteException::class);

        $this->context->runFor(new Tenant(1, 'acme'), function (): void {
            $this->entityManager->getFilters()->disable('tenant');
            $note = $this->entityManager->find(Note::class, 4);
            $this->entityManager->getFilters()->enable('tenant')
                ->setParameter(TenantFilter::PARAMETER, 1);

            self::assertNotNull($note);
            $this->entityManager->remove($note);
            $this->entityManager->flush();
        });
    }

    public function testForeignRowSurvivesARejectedUpdate(): void
    {
        $this->entityManager->getConnection()
            ->executeStatement("INSERT INTO note VALUES (5, 2, 'original')");

        try {
            $this->context->runFor(new Tenant(1, 'acme'), function (): void {
                $this->entityManager->getFilters()->disable('tenant');
                $note = $this->entityManager->find(Note::class, 5);
                $this->entityManager->getFilters()->enable('tenant')
                    ->setParameter(TenantFilter::PARAMETER, 1);

                self::assertNotNull($note);
                $note->body = 'corrupted';

                $this->entityManager->flush();
            });
        } catch (CrossTenantWriteException) {
            // expected
        }

        $body = $this->entityManager->getConnection()
            ->fetchOne('SELECT body FROM note WHERE id = 5');

        self::assertSame('original', $body, 'the blocked write must not have reached the database');
    }

    public function testWriteWithNoActiveTenantIsRejected(): void
    {
        $this->expectException(CrossTenantWriteException::class);

        $this->entityManager->persist($this->note(6, null));
        $this->entityManager->flush();
    }

    /**
     * Shared reference data is deliberately exempt: it has no tenant column and
     * must remain writable regardless of the active tenant.
     */
    public function testSharedEntitiesAreExemptFromTheCheck(): void
    {
        $currency = new Currency();
        $currency->code = 'EUR';
        $currency->label = 'Euro';

        $this->context->runFor(new Tenant(1, 'acme'), function () use ($currency): void {
            $this->entityManager->persist($currency);
            $this->entityManager->flush();
        });

        $stored = $this->entityManager->getConnection()
            ->fetchOne("SELECT label FROM currency WHERE code = 'EUR'");

        self::assertSame('Euro', $stored);
    }

    public function testSharedEntitiesAreWritableWithNoActiveTenant(): void
    {
        $currency = new Currency();
        $currency->code = 'USD';
        $currency->label = 'US Dollar';

        $this->entityManager->persist($currency);
        $this->entityManager->flush();

        $stored = $this->entityManager->getConnection()
            ->fetchOne("SELECT label FROM currency WHERE code = 'USD'");

        self::assertSame('US Dollar', $stored);
    }

    public function testOwnEntityUpdatesNormally(): void
    {
        $this->context->runFor(new Tenant(1, 'acme'), function (): void {
            $this->entityManager->persist($this->note(7, null, 'before'));
            $this->entityManager->flush();
        });

        $this->context->runFor(new Tenant(1, 'acme'), function (): void {
            $note = $this->entityManager->find(Note::class, 7);
            self::assertNotNull($note);
            $note->body = 'after';
            $this->entityManager->flush();
        });

        $body = $this->entityManager->getConnection()
            ->fetchOne('SELECT body FROM note WHERE id = 7');

        self::assertSame('after', $body);
    }

    public function testSharedEntitiesCanBeUpdatedByAnyTenant(): void
    {
        $this->entityManager->getConnection()->executeStatement("INSERT INTO currency VALUES ('EUR', 'Euro')");

        $this->context->runFor(new Tenant(1, 'acme'), function (): void {
            $currency = $this->entityManager->find(Currency::class, 'EUR');
            self::assertNotNull($currency);
            $currency->label = 'euro';
            $this->entityManager->flush();
        });

        self::assertSame('euro', $this->entityManager->getConnection()->fetchOne('SELECT label FROM currency'));
    }
}

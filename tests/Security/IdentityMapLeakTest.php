<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security;

use Feroz\MultiTenancyBundle\Isolation\Discriminator\DiscriminatorIsolationStrategy;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use Feroz\MultiTenancyBundle\Tenant\TenantContext;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Doc;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\TenantFilter;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Regression tests for the central Doctrine finding behind this bundle.
 *
 * Doctrine SQL filters are applied when generating SQL. Any read answered from
 * the UnitOfWork identity map issues no SQL, so no filter runs. The identity
 * map is keyed by class + id and has no notion of a tenant, and row ids collide
 * across tenants by construction.
 *
 * The consequence is that EntityManager::clear() on a tenant switch is a
 * security control rather than an optimisation. These tests pin that down: the
 * "unsafe" cases document the leak that exists without the clear, and the
 * "safe" cases prove runFor() closes it.
 */
#[CoversClass(Tenant::class)]
#[CoversClass(TenantContext::class)]
#[CoversClass(DiscriminatorIsolationStrategy::class)]
final class IdentityMapLeakTest extends DoctrineTestCase
{
    private const int TENANT_A = 1;
    private const int TENANT_B = 2;

    protected function setUp(): void
    {
        parent::setUp();

        // Same primary key in both tenants: this is the collision that makes the
        // identity map dangerous.
        $this->entityManager->getConnection()
            ->executeStatement("INSERT INTO doc VALUES (1, 1, 'TENANT-A-CONFIDENTIAL')");
        $this->entityManager->getConnection()
            ->executeStatement("INSERT INTO doc VALUES (2, 2, 'TENANT-B-CONFIDENTIAL')");
    }

    private function context(): TenantContext
    {
        return new TenantContext(
            new DiscriminatorIsolationStrategy($this->entityManager, 'tenant', TenantFilter::PARAMETER),
            $this->entityManager,
        );
    }

    public function testFilterScopesDqlToTheActiveTenant(): void
    {
        $titles = $this->context()->runFor(new Tenant(self::TENANT_A, 'acme'), function (): array {
            $docs = $this->entityManager->getRepository(Doc::class)->findAll();

            return array_map(static fn (Doc $d): string => $d->title, $docs);
        });

        self::assertSame(['TENANT-A-CONFIDENTIAL'], $titles);
    }

    /**
     * Documents the vulnerability. Without clearing, find() is answered from the
     * identity map, no SQL is issued, and tenant B receives tenant A's row.
     *
     * If this test ever fails, Doctrine has changed its behaviour and the
     * mitigation should be re-examined - it does not mean the bundle is broken.
     */
    public function testIdentityMapLeaksAcrossTenantsWithoutClearing(): void
    {
        $filters = $this->entityManager->getFilters();

        $filters->enable('tenant')->setParameter(TenantFilter::PARAMETER, self::TENANT_A);
        $loadedAsA = $this->entityManager->find(Doc::class, 1);
        self::assertSame('TENANT-A-CONFIDENTIAL', $loadedAsA?->title);

        // Switch tenant the naive way: change the filter, keep the EM warm.
        $filters->enable('tenant')->setParameter(TenantFilter::PARAMETER, self::TENANT_B);
        $leaked = $this->entityManager->find(Doc::class, 1);

        self::assertNotNull($leaked, 'expected the documented identity-map leak');
        self::assertSame(
            'TENANT-A-CONFIDENTIAL',
            $leaked->title,
            'documented leak: the identity map answers before SQL, so the filter never runs',
        );
    }

    /**
     * The same switch performed through runFor() must not leak.
     */
    public function testRunForPreventsTheIdentityMapLeak(): void
    {
        $context = $this->context();

        $context->runFor(new Tenant(self::TENANT_A, 'acme'), function (): void {
            self::assertSame('TENANT-A-CONFIDENTIAL', $this->entityManager->find(Doc::class, 1)?->title);
        });

        $context->runFor(new Tenant(self::TENANT_B, 'globex'), function (): void {
            self::assertNull(
                $this->entityManager->find(Doc::class, 1),
                'tenant B must not see tenant A row id=1',
            );
        });
    }

    public function testNestedRunForDoesNotLeakInnerTenantEntitiesOutward(): void
    {
        $context = $this->context();

        $context->runFor(new Tenant(self::TENANT_A, 'acme'), function () use ($context): void {
            self::assertSame('TENANT-A-CONFIDENTIAL', $this->entityManager->find(Doc::class, 1)?->title);

            $context->runFor(new Tenant(self::TENANT_B, 'globex'), function (): void {
                self::assertSame('TENANT-B-CONFIDENTIAL', $this->entityManager->find(Doc::class, 2)?->title);
            });

            // Back in tenant A: tenant B's row must not be reachable, and it
            // must not have been left in the identity map by the inner scope.
            self::assertNull(
                $this->entityManager->find(Doc::class, 2),
                "inner tenant's entities must not survive into the outer scope",
            );
        });
    }

    public function testTenantScopeIsRestoredAfterAnExceptionSoLaterReadsStayFiltered(): void
    {
        $context = $this->context();

        try {
            $context->runFor(new Tenant(self::TENANT_A, 'acme'), function (): void {
                $this->entityManager->find(Doc::class, 1);

                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException) {
            // expected
        }

        $context->runFor(new Tenant(self::TENANT_B, 'globex'), function (): void {
            self::assertNull(
                $this->entityManager->find(Doc::class, 1),
                'a failed scope must not leave tenant A entities behind',
            );
        });
    }

    /**
     * Raw DBAL bypasses ORM filters entirely. Asserted so the limitation is
     * known and documented rather than discovered in production; the mitigation
     * is the schema audit command, not the filter.
     */
    public function testRawDbalBypassesTheFilterAsDocumented(): void
    {
        $rows = $this->context()->runFor(new Tenant(self::TENANT_A, 'acme'), fn (): array => $this->entityManager
            ->getConnection()
            ->fetchAllAssociative('SELECT id FROM doc'));

        self::assertCount(2, $rows, 'documented limitation: DBAL does not apply ORM filters');
    }
}

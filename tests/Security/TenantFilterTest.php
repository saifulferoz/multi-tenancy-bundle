<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Feroz\MultiTenancyBundle\Doctrine\Filter\TenantFilter;
use Feroz\MultiTenancyBundle\Doctrine\TenantMetadataRegistry;
use Feroz\MultiTenancyBundle\Doctrine\UnmarkedEntityPolicy;
use Feroz\MultiTenancyBundle\Exception\MisconfiguredFilterException;
use Feroz\MultiTenancyBundle\Exception\NoTenantResolvedException;
use Feroz\MultiTenancyBundle\Isolation\Discriminator\DiscriminatorIsolationStrategy;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use Feroz\MultiTenancyBundle\Tenant\TenantContext;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Currency;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Note;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The production filter, driven by the attribute metadata registry rather than
 * a hard-coded field name.
 */
#[CoversClass(TenantMetadataRegistry::class)]
#[CoversClass(MisconfiguredFilterException::class)]
#[CoversClass(NoTenantResolvedException::class)]
#[CoversClass(DiscriminatorIsolationStrategy::class)]
#[CoversClass(Tenant::class)]
#[CoversClass(TenantContext::class)]
#[CoversClass(TenantFilter::class)]
final class TenantFilterTest extends TestCase
{
    private EntityManagerInterface $entityManager;
    private TenantContext $context;

    protected function setUp(): void
    {
        $config = OrmConfigFactory::create([__DIR__.'/Fixtures'], TenantFilter::class);

        $connection = DriverManager::getConnection(
            ['driver' => 'pdo_sqlite', 'memory' => true],
            $config,
        );
        $this->entityManager = new EntityManager($connection, $config);

        $connection->executeStatement(
            'CREATE TABLE note (id INTEGER PRIMARY KEY, tenant_id INTEGER, body TEXT NOT NULL)'
        );
        $connection->executeStatement(
            'CREATE TABLE currency (code TEXT PRIMARY KEY, label TEXT NOT NULL)'
        );
        $connection->executeStatement("INSERT INTO note VALUES (1, 1, 'tenant-1 note')");
        $connection->executeStatement("INSERT INTO note VALUES (2, 2, 'tenant-2 note')");
        $connection->executeStatement("INSERT INTO currency VALUES ('EUR', 'Euro')");

        // Doc is unmarked, so the registry must be permissive here.
        TenantFilter::setMetadataRegistry(new TenantMetadataRegistry(UnmarkedEntityPolicy::Allow));

        $this->context = new TenantContext(
            new DiscriminatorIsolationStrategy($this->entityManager, 'tenant', TenantFilter::PARAMETER),
            $this->entityManager,
        );
    }

    public function testFiltersTenantAwareEntitiesByAttribute(): void
    {
        $bodies = $this->context->runFor(new Tenant(1, 'acme'), function (): array {
            $notes = $this->entityManager->getRepository(Note::class)->findAll();

            return array_map(static fn (Note $n): string => $n->body, $notes);
        });

        self::assertSame(['tenant-1 note'], $bodies);
    }

    public function testOtherTenantSeesItsOwnRowsOnly(): void
    {
        $bodies = $this->context->runFor(new Tenant(2, 'globex'), function (): array {
            $notes = $this->entityManager->getRepository(Note::class)->findAll();

            return array_map(static fn (Note $n): string => $n->body, $notes);
        });

        self::assertSame(['tenant-2 note'], $bodies);
    }

    /**
     * Shared reference data must stay visible: applying a tenant predicate to a
     * table with no tenant column would fail, or silently return nothing.
     */
    public function testSharedEntitiesAreNotFiltered(): void
    {
        $labels = $this->context->runFor(new Tenant(1, 'acme'), function (): array {
            $rows = $this->entityManager->getRepository(Currency::class)->findAll();

            return array_map(static fn (Currency $c): string => $c->label, $rows);
        });

        self::assertSame(['Euro'], $labels);
    }

    public function testReadingIsRefusedOnceATenantScopeHasEnded(): void
    {
        $this->context->runFor(new Tenant(1, 'acme'), static fn () => null);

        $this->expectException(NoTenantResolvedException::class);

        $this->entityManager->getRepository(Note::class)->findAll();
    }

    /**
     * An unconfigured filter must fail rather than quietly emitting an
     * unfiltered query. FilterCollection::disable() discards the instance, so
     * a per-instance registry would silently vanish on the next enable().
     */
    public function testUnconfiguredFilterFailsClosed(): void
    {
        TenantFilter::resetMetadataRegistry();

        $this->expectException(MisconfiguredFilterException::class);

        $this->context->runFor(new Tenant(1, 'acme'), function (): void {
            $this->entityManager->getRepository(Note::class)->findAll();
        });
    }

    /**
     * The registry survives the enable/disable cycle that runFor() performs on
     * every tenant switch.
     */
    public function testFilterStaysConfiguredAcrossTenantSwitches(): void
    {
        $first = $this->context->runFor(new Tenant(1, 'acme'), fn (): int => \count(
            $this->entityManager->getRepository(Note::class)->findAll()
        ));

        $second = $this->context->runFor(new Tenant(2, 'globex'), fn (): int => \count(
            $this->entityManager->getRepository(Note::class)->findAll()
        ));

        self::assertSame(1, $first);
        self::assertSame(1, $second);
    }

    protected function tearDown(): void
    {
        TenantFilter::resetMetadataRegistry();
    }
}

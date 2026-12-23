<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Feroz\MultiTenancyBundle\Doctrine\Filter\TenantFilter;
use Feroz\MultiTenancyBundle\Doctrine\TenantFilterInitializer;
use Feroz\MultiTenancyBundle\Doctrine\TenantMetadataRegistry;
use Feroz\MultiTenancyBundle\Doctrine\UnmarkedEntityPolicy;
use Feroz\MultiTenancyBundle\Isolation\Discriminator\DiscriminatorIsolationStrategy;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use Feroz\MultiTenancyBundle\Tenant\TenantContext;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Note;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The filter's metadata registry is held statically, and TenantFilterInitializer
 * installs it on kernel.request and console.command. Plenty of code reaches the
 * EntityManager without either firing - functional tests, data fixtures,
 * Messenger workers between messages - and all of them hit an unconfigured
 * filter that fails closed. Correct, but useless when nothing ever offered an
 * opportunity to configure it.
 *
 * So the initializer also installs at construction, and the discriminator
 * strategy takes one, which guarantees the registry is present before the
 * strategy can enable the filter.
 */
#[CoversClass(TenantFilter::class)]
#[CoversClass(TenantMetadataRegistry::class)]
#[CoversClass(Tenant::class)]
#[CoversClass(TenantContext::class)]
#[CoversClass(TenantFilterInitializer::class)]
#[CoversClass(DiscriminatorIsolationStrategy::class)]
final class FilterInitializationTest extends TestCase
{
    protected function setUp(): void
    {
        // Simulates a process where no request or command has run.
        TenantFilter::resetMetadataRegistry();
    }

    protected function tearDown(): void
    {
        TenantFilter::resetMetadataRegistry();
    }

    private function entityManager(): EntityManager
    {
        $config = OrmConfigFactory::create([__DIR__.'/Fixtures'], TenantFilter::class);

        $connection = DriverManager::getConnection(
            ['driver' => 'pdo_sqlite', 'memory' => true],
            $config,
        );

        $connection->executeStatement(
            'CREATE TABLE note (id INTEGER PRIMARY KEY, tenant_id INTEGER, body TEXT NOT NULL)'
        );
        $connection->executeStatement("INSERT INTO note VALUES (1, 1, 'tenant-1 note')");
        $connection->executeStatement("INSERT INTO note VALUES (2, 2, 'tenant-2 note')");

        return new EntityManager($connection, $config);
    }

    public function testConstructingTheInitializerInstallsTheRegistry(): void
    {
        new TenantFilterInitializer(new TenantMetadataRegistry(UnmarkedEntityPolicy::Allow));

        // Reaching the filter without any event having fired must now work.
        $entityManager = $this->entityManager();
        $context = new TenantContext(
            new DiscriminatorIsolationStrategy($entityManager, 'tenant', TenantFilter::PARAMETER),
            $entityManager,
        );

        $bodies = $context->runFor(new Tenant(1, 'acme'), function () use ($entityManager): array {
            $notes = $entityManager->getRepository(Note::class)->findAll();

            return array_map(static fn (Note $n): string => $n->body, $notes);
        });

        self::assertSame(['tenant-1 note'], $bodies);
    }

    /**
     * The case that matters for functional tests and fixtures: the application
     * never constructs the initializer itself, it only builds the strategy.
     */
    public function testTheStrategyInstallsTheRegistryWithoutAnyEvent(): void
    {
        $entityManager = $this->entityManager();

        $strategy = new DiscriminatorIsolationStrategy(
            $entityManager,
            'tenant',
            TenantFilter::PARAMETER,
            new TenantFilterInitializer(new TenantMetadataRegistry(UnmarkedEntityPolicy::Allow)),
        );

        $context = new TenantContext($strategy, $entityManager);

        $bodies = $context->runFor(new Tenant(2, 'globex'), function () use ($entityManager): array {
            $notes = $entityManager->getRepository(Note::class)->findAll();

            return array_map(static fn (Note $n): string => $n->body, $notes);
        });

        self::assertSame(['tenant-2 note'], $bodies, 'the filter must be configured and scoping');
    }

    /**
     * The initializer stays optional, so an application wiring the strategy by
     * hand is not forced to know about it.
     */
    public function testTheStrategyStillWorksWithoutAnInitializer(): void
    {
        TenantFilter::setMetadataRegistry(new TenantMetadataRegistry(UnmarkedEntityPolicy::Allow));

        $entityManager = $this->entityManager();
        $context = new TenantContext(
            new DiscriminatorIsolationStrategy($entityManager, 'tenant', TenantFilter::PARAMETER),
            $entityManager,
        );

        $count = $context->runFor(new Tenant(1, 'acme'), fn (): int => \count(
            $entityManager->getRepository(Note::class)->findAll()
        ));

        self::assertSame(1, $count);
    }
}

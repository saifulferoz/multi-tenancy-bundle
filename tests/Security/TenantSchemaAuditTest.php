<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Feroz\MultiTenancyBundle\Command\TenantSchemaAuditCommand;
use Feroz\MultiTenancyBundle\Doctrine\Audit\AuditFinding;
use Feroz\MultiTenancyBundle\Doctrine\Audit\AuditSeverity;
use Feroz\MultiTenancyBundle\Doctrine\Audit\TenantSchemaAuditor;
use Feroz\MultiTenancyBundle\Doctrine\TenantMetadataRegistry;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Audit\CompositeUniqueFields;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Audit\CompositeUniqueSlug;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Audit\ConstraintWithoutTenant;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Audit\GloballyUniqueSlug;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Audit\MissingTenantField;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Audit\SharedLookup;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Audit\SharedPointingAtTenantData;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Audit\Unmarked;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The runtime filter is application-level: it constrains reads but says nothing
 * about whether the schema lets two tenants collide. UNIQUE(slug) on a
 * tenant-aware entity is correct for every query and fails only when a second
 * tenant picks a slug the first already used.
 */
#[CoversClass(AuditFinding::class)]
#[CoversClass(TenantMetadataRegistry::class)]
#[CoversClass(TenantSchemaAuditor::class)]
#[CoversClass(TenantSchemaAuditCommand::class)]
final class TenantSchemaAuditTest extends TestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $config = OrmConfigFactory::create([__DIR__.'/Fixtures/Audit']);

        $this->entityManager = new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config),
            $config,
        );
    }

    private function auditor(): TenantSchemaAuditor
    {
        return new TenantSchemaAuditor($this->entityManager, new TenantMetadataRegistry());
    }

    /**
     * @return list<AuditFinding>
     */
    private function findingsFor(string $entityClass): array
    {
        return array_values(array_filter(
            $this->auditor()->audit(),
            static fn (AuditFinding $f): bool => $f->entityClass === $entityClass,
        ));
    }

    /**
     * The headline case.
     */
    public function testGlobalUniqueConstraintOnATenantAwareEntityIsAnError(): void
    {
        $findings = $this->findingsFor(GloballyUniqueSlug::class);

        self::assertCount(1, $findings);
        self::assertSame(AuditSeverity::Error, $findings[0]->severity);
        self::assertStringContainsString('slug', $findings[0]->summary);
    }

    public function testTheFindingExplainsTheFix(): void
    {
        $findings = $this->findingsFor(GloballyUniqueSlug::class);

        self::assertStringContainsString('tenant_id', $findings[0]->detail);
        self::assertStringContainsString('UniqueConstraint', $findings[0]->detail);
    }

    /**
     * The corrected form must not be reported, or the audit is noise.
     */
    public function testACompositeConstraintIncludingTheTenantIsClean(): void
    {
        $errors = array_filter(
            $this->findingsFor(CompositeUniqueSlug::class),
            static fn (AuditFinding $f): bool => AuditSeverity::Error === $f->severity,
        );

        self::assertSame([], $errors);
    }

    /**
     * Shared data holding a reference to one tenant's row is not shared at all.
     */
    public function testSharedEntityReferencingTenantDataIsAnError(): void
    {
        $findings = $this->findingsFor(SharedPointingAtTenantData::class);

        self::assertCount(1, $findings);
        self::assertSame(AuditSeverity::Error, $findings[0]->severity);
        self::assertStringContainsString('tenant-owned', $findings[0]->summary);
    }

    public function testAuditCoversEveryMappedEntity(): void
    {
        $audited = array_unique(array_map(
            static fn (AuditFinding $f): string => $f->entityClass,
            $this->auditor()->audit(),
        ));

        self::assertContains(GloballyUniqueSlug::class, $audited);
        self::assertContains(SharedPointingAtTenantData::class, $audited);
    }

    public function testCommandFailsWhenErrorsAreFound(): void
    {
        $tester = new CommandTester(new TenantSchemaAuditCommand($this->auditor()));

        $exit = $tester->execute([]);

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('GloballyUniqueSlug', $tester->getDisplay());
    }

    public function testCommandReportsCountsPerSeverity(): void
    {
        $tester = new CommandTester(new TenantSchemaAuditCommand($this->auditor()));
        $tester->execute([]);

        self::assertMatchesRegularExpression('/\d+ error\(s\), \d+ warning\(s\)/', $tester->getDisplay());
    }

    public function testCommandSucceedsOnACleanMapping(): void
    {
        $config = OrmConfigFactory::create([__DIR__.'/Fixtures/Clean']);
        $em = new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config),
            $config,
        );

        $tester = new CommandTester(new TenantSchemaAuditCommand(
            new TenantSchemaAuditor($em, new TenantMetadataRegistry()),
        ));

        $exit = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertStringContainsString('No tenancy problems', $tester->getDisplay());
    }

    public function testAConstraintDeclaredByPropertyNameIsUnderstood(): void
    {
        self::assertSame([], $this->findingsFor(CompositeUniqueFields::class));
    }

    public function testANamedConstraintWithoutTheTenantIsAnError(): void
    {
        $findings = $this->findingsFor(ConstraintWithoutTenant::class);

        self::assertSame(
            ['Unique constraint "uniq_code" omits the tenant column', 'Association "lookup" points at shared entity '.SharedLookup::class],
            array_map(static fn (AuditFinding $finding): string => $finding->summary, $findings),
        );
        self::assertStringContainsString('UNIQUE(tenant_id, code)', $findings[0]->detail);
        self::assertSame(AuditSeverity::Warning, $findings[1]->severity);
    }

    public function testAnUnmarkedEntityIsReported(): void
    {
        self::assertStringContainsString('neither', $this->findingsFor(Unmarked::class)[0]->summary);
    }

    public function testAMissingTenantColumnIsReported(): void
    {
        self::assertStringContainsString('not mapped', $this->findingsFor(MissingTenantField::class)[0]->summary);
    }

    /**
     * Tenants share no table, so neither a tenant column nor a composite key
     * is needed. An entity saying nothing about tenancy is still an error.
     */
    public function testColumnsAreNotAuditedWithOneDatabasePerTenant(): void
    {
        $auditor = new TenantSchemaAuditor($this->entityManager, new TenantMetadataRegistry(), tenantsShareTables: false);

        $errors = array_filter(
            $auditor->audit(),
            static fn (AuditFinding $finding): bool => AuditSeverity::Error === $finding->severity,
        );

        self::assertEqualsCanonicalizing(
            [Unmarked::class, SharedPointingAtTenantData::class],
            array_map(static fn (AuditFinding $finding): string => $finding->entityClass, array_values($errors)),
        );
    }

    public function testWarningsFailOnlyUnderStrict(): void
    {
        $config = OrmConfigFactory::create([__DIR__.'/Fixtures/Warning']);
        $entityManager = new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config),
            $config,
        );
        $tester = new CommandTester(new TenantSchemaAuditCommand(
            new TenantSchemaAuditor($entityManager, new TenantMetadataRegistry()),
        ));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('points at shared entity', $tester->getDisplay());
        self::assertSame(Command::FAILURE, $tester->execute(['--strict' => true]));
    }
}

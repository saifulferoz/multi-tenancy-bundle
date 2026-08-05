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
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Audit\CompositeUniqueSlug;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Audit\GloballyUniqueSlug;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Audit\SharedPointingAtTenantData;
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
}

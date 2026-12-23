<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Functional;

use Feroz\MultiTenancyBundle\Exception\CrossTenantWriteException;
use Feroz\MultiTenancyBundle\Exception\NoTenantResolvedException;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use Feroz\MultiTenancyBundle\Tests\Functional\App\Central\Organisation;
use Feroz\MultiTenancyBundle\Tests\Functional\App\TenantData\Project;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

final class DatabaseStrategyTest extends FunctionalTestCase
{
    public function testEachTenantReadsItsOwnDatabase(): void
    {
        $this->bootDatabase();

        self::assertSame(['acme invoice'], $this->context()->runFor($this->tenant('acme'), $this->invoiceTitles(...)));
        self::assertSame(['globex invoice'], $this->context()->runFor($this->tenant('globex'), $this->invoiceTitles(...)));
    }

    public function testReadingBeforeAnyTenantIsRefused(): void
    {
        $this->bootDatabase();

        $this->expectException(NoTenantResolvedException::class);

        $this->invoiceTitles();
    }

    public function testReadingAfterATenantScopeEndsIsRefused(): void
    {
        $this->bootDatabase();
        $this->context()->runFor($this->tenant('acme'), $this->invoiceTitles(...));

        $this->expectException(NoTenantResolvedException::class);

        $this->invoiceTitles();
    }

    public function testEntitiesNeedNoTenantColumn(): void
    {
        $this->bootDatabase();

        $names = $this->context()->runFor($this->tenant('acme'), function (): array {
            $this->entityManager()->persist(new Project('second'));
            $this->entityManager()->flush();

            return array_map(
                static fn (Project $project): string => $project->name,
                $this->entityManager()->getRepository(Project::class)->findAll(),
            );
        });

        self::assertSame(['acme project', 'second'], $names);
    }

    public function testWritingWithNoTenantIsRefused(): void
    {
        $this->bootDatabase();
        $this->entityManager()->persist(new Project('orphan'));

        $this->expectException(CrossTenantWriteException::class);

        $this->entityManager()->flush();
    }

    public function testTheTenantListIsReadFromTheCentralDatabaseInsideATenant(): void
    {
        $this->bootDatabase();

        $identifier = $this->context()->runFor(
            $this->tenant('acme'),
            fn (): string => $this->tenant('globex')->getIdentifier(),
        );

        self::assertSame('globex', $identifier);
    }

    /**
     * Read through the switched connection, the tenant list would come from
     * whichever tenant's database happened to be active.
     */
    public function testATenantListOnTheSwitchedConnectionIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('registry.entity_manager');

        $this->boot(
            [
                'strategy' => 'database',
                'database' => ['dsn_template' => 'sqlite:///'.$this->dir.'/tenant_%%identifier%%.sqlite'],
                'registry' => ['entity' => Organisation::class],
                'resolvers' => ['subdomain' => ['enabled' => false]],
            ],
            $this->twoDatabases(),
        );
    }

    public function testAnUnknownRegistryEntityManagerIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"nope"');

        $this->bootDatabase(['registry' => ['entity' => Organisation::class, 'entity_manager' => 'nope']]);
    }

    public function testDeletingAnEntityWithNoTenantColumnWorksInsideATenant(): void
    {
        $this->bootDatabase();

        $left = $this->context()->runFor($this->tenant('acme'), function (): int {
            $repository = $this->entityManager()->getRepository(Project::class);
            $this->entityManager()->remove($repository->findAll()[0]);
            $this->entityManager()->flush();

            return $repository->count([]);
        });

        self::assertSame(0, $left);
    }

    public function testASecondEntityManagerOnTheSwitchedConnectionCannotHoldTheTenantList(): void
    {
        $doctrine = $this->twoDatabases();
        self::assertIsArray($doctrine['orm']);
        self::assertIsArray($doctrine['orm']['entity_managers']);
        $doctrine['orm']['entity_managers']['central'] = ['connection' => 'app', 'mappings' => self::mapping('Central')];

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('switched per tenant');

        $this->boot(
            [
                'strategy' => 'database',
                'database' => ['dsn_template' => 'sqlite:///'.$this->dir.'/tenant_%%identifier%%.sqlite'],
                'registry' => ['entity' => Organisation::class, 'entity_manager' => 'central'],
                'resolvers' => ['subdomain' => ['enabled' => false]],
            ],
            $doctrine,
        );
    }

    public function testTheTenantListMayLiveOutsideDoctrine(): void
    {
        $this->boot(
            [
                'strategy' => 'database',
                'database' => ['dsn_template' => 'sqlite:///'.$this->dir.'/tenant_%%identifier%%.sqlite'],
                'resolvers' => ['subdomain' => ['enabled' => false]],
            ],
            $this->twoDatabases(),
        );

        self::assertSame(1, $this->context()->runFor(
            new Tenant(1, 'acme'),
            fn (): mixed => $this->entityManager()->getConnection()->fetchOne('SELECT 1'),
        ));
    }
}

<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Functional;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Feroz\MultiTenancyBundle\Doctrine\Filter\TenantFilter;
use Feroz\MultiTenancyBundle\Tenant\Registry\TenantRegistryInterface;
use Feroz\MultiTenancyBundle\Tenant\TenantContext;
use Feroz\MultiTenancyBundle\Tenant\TenantContextInterface;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;
use Feroz\MultiTenancyBundle\Tests\Functional\App\Central\Organisation;
use Feroz\MultiTenancyBundle\Tests\Functional\App\TenantData\Invoice;
use Feroz\MultiTenancyBundle\Tests\Functional\App\TestKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

abstract class FunctionalTestCase extends TestCase
{
    protected string $dir;
    private ?TestKernel $kernel = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mt-functional-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        // Another test may have installed a registry; an application starts
        // with none, and that is the state worth testing.
        TenantFilter::resetMetadataRegistry();
    }

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        $this->kernel = null;
        (new Filesystem())->remove($this->dir);

        // Booting a debug kernel installs Symfony's handlers.
        restore_exception_handler();
    }

    /**
     * One database, told apart by a tenant column.
     *
     * @param array<string, mixed> $tenancy
     * @param array<string, mixed> $framework
     */
    protected function bootDiscriminator(array $tenancy = [], array $framework = []): void
    {
        $this->boot(
            [
                'registry' => ['entity' => Organisation::class],
                'resolvers' => ['subdomain' => ['base_domain' => 'app.test']],
                ...$tenancy,
            ],
            [
                'dbal' => ['driver' => 'pdo_sqlite', 'path' => $this->dir.'/shared.sqlite'],
                'orm' => TestKernel::orm(['mappings' => [
                    ...self::mapping('Central'),
                    ...self::mapping('TenantData'),
                ]]),
            ],
            $framework,
        );

        $this->createSchema($this->entityManager());
        $this->seedOrganisations($this->entityManager());
        $connection = $this->entityManager()->getConnection();
        $connection->insert('invoice', ['tenant_id' => 1, 'title' => 'acme invoice']);
        $connection->insert('invoice', ['tenant_id' => 2, 'title' => 'globex invoice']);
    }

    /**
     * One database per tenant, plus a central one holding the tenant list.
     *
     * @param array<string, mixed> $tenancy
     */
    protected function bootDatabase(array $tenancy = []): void
    {
        $this->boot(
            [
                'strategy' => 'database',
                'database' => ['dsn_template' => 'sqlite:///'.$this->dir.'/tenant_%%identifier%%.sqlite'],
                'registry' => ['entity' => Organisation::class, 'entity_manager' => 'central'],
                'resolvers' => ['subdomain' => ['base_domain' => 'app.test']],
                ...$tenancy,
            ],
            $this->twoDatabases(),
        );

        $this->createSchema($this->entityManager('central'));
        $this->seedOrganisations($this->entityManager('central'));

        foreach (['tenant_acme' => 'acme', 'tenant_globex' => 'globex', 'default' => 'default database'] as $file => $label) {
            $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->dir.'/'.$file.'.sqlite']);
            $connection->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, tenant_id INTEGER, title TEXT NOT NULL)');
            $connection->executeStatement('CREATE TABLE project (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
            $connection->insert('invoice', ['title' => $label.' invoice']);
            $connection->insert('project', ['name' => $label.' project']);
            $connection->close();
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function twoDatabases(): array
    {
        return [
            'dbal' => [
                // Deliberately not named "default".
                'default_connection' => 'app',
                'connections' => [
                    'app' => ['driver' => 'pdo_sqlite', 'path' => $this->dir.'/default.sqlite'],
                    'central' => ['driver' => 'pdo_sqlite', 'path' => $this->dir.'/central.sqlite'],
                ],
            ],
            'orm' => TestKernel::orm([
                'default_entity_manager' => 'tenant',
                'entity_managers' => [
                    'tenant' => ['connection' => 'app', 'mappings' => self::mapping('TenantData')],
                    'central' => ['connection' => 'central', 'mappings' => self::mapping('Central')],
                ],
            ]),
        ];
    }

    /**
     * @param array<string, mixed> $tenancy
     * @param array<string, mixed> $doctrine
     * @param array<string, mixed> $framework
     */
    protected function boot(array $tenancy, array $doctrine, array $framework = []): void
    {
        $this->kernel = new TestKernel($this->dir, $tenancy, $doctrine, $framework);
        $this->kernel->boot();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    protected static function mapping(string $directory): array
    {
        return [$directory => [
            'type' => 'attribute',
            'is_bundle' => false,
            'dir' => __DIR__.'/App/'.$directory,
            'prefix' => 'Feroz\MultiTenancyBundle\Tests\Functional\App\\'.$directory,
        ]];
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    protected function service(string $class, ?string $id = null): object
    {
        self::assertNotNull($this->kernel, 'boot a kernel first');
        $service = $this->kernel->getContainer()->get($id ?? $class);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    protected function kernel(): TestKernel
    {
        self::assertNotNull($this->kernel, 'boot a kernel first');

        return $this->kernel;
    }

    protected function entityManager(?string $name = null): EntityManagerInterface
    {
        return $this->service(
            EntityManagerInterface::class,
            null === $name ? 'doctrine.orm.entity_manager' : 'doctrine.orm.'.$name.'_entity_manager',
        );
    }

    protected function context(): TenantContextInterface
    {
        return $this->service(TenantContextInterface::class, TenantContext::class);
    }

    protected function tenant(string $identifier): TenantInterface
    {
        $tenant = $this->service(TenantRegistryInterface::class)->findByIdentifier($identifier);
        self::assertNotNull($tenant);

        return $tenant;
    }

    /**
     * @return list<string>
     */
    protected function invoiceTitles(): array
    {
        return array_map(
            static fn (Invoice $invoice): string => $invoice->title,
            array_values($this->entityManager()->getRepository(Invoice::class)->findAll()),
        );
    }

    private function createSchema(EntityManagerInterface $entityManager): void
    {
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());
    }

    private function seedOrganisations(EntityManagerInterface $entityManager): void
    {
        $entityManager->getConnection()->insert('organisation', ['id' => 1, 'identifier' => 'acme', 'active' => 1]);
        $entityManager->getConnection()->insert('organisation', ['id' => 2, 'identifier' => 'globex', 'active' => 1]);
    }
}

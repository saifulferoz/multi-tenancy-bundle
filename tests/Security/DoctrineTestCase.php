<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\ORMSetup;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\TenantFilter;
use PHPUnit\Framework\TestCase;

abstract class DoctrineTestCase extends TestCase
{
    protected EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $config = ORMSetup::createAttributeMetadataConfiguration(
            [__DIR__.'/Fixtures'],
            isDevMode: true,
        );
        $config->addFilter('tenant', TenantFilter::class);

        if (\PHP_VERSION_ID >= 80400) {
            // Required by ORM 3 on PHP >= 8.4; the legacy lazy-ghost path was
            // removed in symfony/var-exporter 8.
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
        $connection->executeStatement(
            'CREATE TABLE note (id INTEGER PRIMARY KEY, tenant_id INTEGER, body TEXT NOT NULL)'
        );
        $connection->executeStatement(
            'CREATE TABLE currency (code TEXT PRIMARY KEY, label TEXT NOT NULL)'
        );
        $connection->executeStatement(
            'CREATE TABLE tenant (id INTEGER PRIMARY KEY, identifier TEXT NOT NULL UNIQUE, active INTEGER NOT NULL)'
        );
    }
}

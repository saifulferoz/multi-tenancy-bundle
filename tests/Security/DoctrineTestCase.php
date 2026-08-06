<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\TenantFilter;
use PHPUnit\Framework\TestCase;

abstract class DoctrineTestCase extends TestCase
{
    protected EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $config = OrmConfigFactory::create([__DIR__.'/Fixtures'], TenantFilter::class);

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
        $connection->executeStatement(
            'CREATE TABLE trait_note (id INTEGER PRIMARY KEY, tenant_id INTEGER, body TEXT NOT NULL)'
        );
    }
}

<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Unit\Doctrine;

use Feroz\MultiTenancyBundle\Doctrine\Filter\TenantDatabaseFilter;
use Feroz\MultiTenancyBundle\Doctrine\Filter\TenantFilter;
use Feroz\MultiTenancyBundle\Doctrine\TenantFilterInitializer;
use Feroz\MultiTenancyBundle\Doctrine\TenantMetadata;
use Feroz\MultiTenancyBundle\Doctrine\TenantMetadataRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(TenantDatabaseFilter::class)]
#[CoversClass(TenantFilter::class)]
#[CoversClass(TenantMetadataRegistry::class)]
#[CoversClass(TenantFilterInitializer::class)]
#[CoversClass(TenantMetadata::class)]
final class TenantFilterInitializerTest extends TestCase
{
    /**
     * @return iterable<string, array{\Closure(TenantFilterInitializer): void}>
     */
    public static function events(): iterable
    {
        yield 'a request' => [static fn (TenantFilterInitializer $initializer) => $initializer->onKernelRequest()];
        yield 'a command' => [static fn (TenantFilterInitializer $initializer) => $initializer->onConsoleCommand()];
    }

    /**
     * Two kernels in one process share the static registry, so each has to
     * claim it again when its turn comes.
     *
     * @param \Closure(TenantFilterInitializer): void $event
     */
    #[DataProvider('events')]
    public function testEachEventInstallsTheRegistryAgain(\Closure $event): void
    {
        $registry = new TenantMetadataRegistry();
        $initializer = new TenantFilterInitializer($registry);
        TenantFilter::resetMetadataRegistry();

        $event($initializer);

        $installed = (new \ReflectionClass(TenantDatabaseFilter::class))->getParentClass();
        self::assertNotFalse($installed);
        self::assertSame($registry, $installed->getStaticPropertyValue('registry'));
    }

    public function testOnlyTenantAwareEntitiesHaveATenantField(): void
    {
        self::assertSame('tenantId', TenantMetadata::aware('tenantId')->requireField());

        $this->expectException(\LogicException::class);

        TenantMetadata::shared()->requireField();
    }
}

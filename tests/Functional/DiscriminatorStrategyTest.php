<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Functional;

use Feroz\MultiTenancyBundle\Exception\CrossTenantWriteException;
use Feroz\MultiTenancyBundle\Exception\MisconfiguredFilterException;
use Feroz\MultiTenancyBundle\Exception\NoTenantResolvedException;
use Feroz\MultiTenancyBundle\Tenant\Registry\TenantRegistryInterface;
use Feroz\MultiTenancyBundle\Tests\Functional\App\Central\Organisation;
use Feroz\MultiTenancyBundle\Tests\Functional\App\TenantData\Invoice;
use Feroz\MultiTenancyBundle\Tests\Functional\App\TenantData\Project;

final class DiscriminatorStrategyTest extends FunctionalTestCase
{
    public function testEachTenantReadsItsOwnRowsWithNoDoctrineFilterConfiguration(): void
    {
        $this->bootDiscriminator();

        self::assertSame(['acme invoice'], $this->context()->runFor($this->tenant('acme'), $this->invoiceTitles(...)));
        self::assertSame(['globex invoice'], $this->context()->runFor($this->tenant('globex'), $this->invoiceTitles(...)));
    }

    public function testReadingBeforeAnyTenantIsRefused(): void
    {
        $this->bootDiscriminator();

        $this->expectException(NoTenantResolvedException::class);
        $this->expectExceptionMessage(Invoice::class);

        $this->invoiceTitles();
    }

    public function testReadingAfterATenantScopeEndsIsRefused(): void
    {
        $this->bootDiscriminator();
        $this->context()->runFor($this->tenant('acme'), $this->invoiceTitles(...));

        $this->expectException(NoTenantResolvedException::class);

        $this->invoiceTitles();
    }

    public function testSharedEntitiesStayReadableWithNoTenant(): void
    {
        $this->bootDiscriminator();

        self::assertCount(2, $this->entityManager()->getRepository(Organisation::class)->findAll());
    }

    public function testAnApplicationDeclaredFilterIsKept(): void
    {
        $this->boot(
            ['resolvers' => ['subdomain' => ['enabled' => false]]],
            [
                'dbal' => ['driver' => 'pdo_sqlite', 'memory' => true],
                'orm' => App\TestKernel::orm([
                    'mappings' => self::mapping('TenantData'),
                    'filters' => ['tenant' => ['class' => App\CustomTenantFilter::class, 'enabled' => false]],
                ]),
            ],
        );

        self::assertInstanceOf(App\CustomTenantFilter::class, $this->entityManager()->getFilters()->getFilter('tenant'));
    }

    /**
     * A worker lives for hours. A tenant suspended meanwhile must not keep
     * being served from the registry's memo.
     */
    public function testASuspendedTenantIsNoticedAfterTheServicesAreReset(): void
    {
        $this->bootDiscriminator();
        self::assertTrue($this->tenant('acme')->isActive());
        $this->entityManager()->getConnection()->update('organisation', ['active' => 0], ['id' => 1]);

        $this->service(\Symfony\Contracts\Service\ResetInterface::class, 'services_resetter')->reset();

        self::assertFalse($this->service(TenantRegistryInterface::class)->findByIdentifier('acme')?->isActive());
    }

    public function testReadingATenantAwareEntityWithNoTenantColumnIsRefused(): void
    {
        $this->bootDiscriminator();

        $this->expectException(MisconfiguredFilterException::class);

        $this->context()->runFor(
            $this->tenant('acme'),
            fn (): array => $this->entityManager()->getRepository(Project::class)->findAll(),
        );
    }

    public function testWritingATenantAwareEntityWithNoTenantColumnIsRefused(): void
    {
        $this->bootDiscriminator();

        $this->expectException(MisconfiguredFilterException::class);

        $this->context()->runFor($this->tenant('acme'), function (): void {
            $this->entityManager()->persist(new Project('unscoped'));
            $this->entityManager()->flush();
        });
    }

    /**
     * Rows from before tenancy, or written outside Doctrine, belong to nobody.
     */
    public function testChangingARowThatHasNoTenantIsRefused(): void
    {
        $this->bootDiscriminator();

        $this->expectException(CrossTenantWriteException::class);

        $this->context()->runFor($this->tenant('acme'), function (): void {
            $entityManager = $this->entityManager();
            $invoice = $entityManager->getRepository(Invoice::class)->findAll()[0];
            $entityManager->getClassMetadata(Invoice::class)->setFieldValue($invoice, 'tenantId', null);
            $entityManager->flush();
        });
    }
}

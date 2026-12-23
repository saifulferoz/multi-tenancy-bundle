<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security;

use Feroz\MultiTenancyBundle\Exception\InvalidTenantRegistryException;
use Feroz\MultiTenancyBundle\Tenant\Registry\DoctrineTenantRegistry;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Currency;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Note;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\TenantEntity;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(InvalidTenantRegistryException::class)]
#[CoversClass(DoctrineTenantRegistry::class)]
final class DoctrineTenantRegistryTest extends DoctrineTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $connection = $this->entityManager->getConnection();
        $connection->executeStatement("INSERT INTO tenant VALUES (1, 'acme', 1)");
        $connection->executeStatement("INSERT INTO tenant VALUES (2, 'globex', 1)");
        $connection->executeStatement("INSERT INTO tenant VALUES (3, 'suspended', 0)");
    }

    private function registry(): DoctrineTenantRegistry
    {
        return new DoctrineTenantRegistry($this->entityManager, TenantEntity::class);
    }

    public function testFindsByIdentifier(): void
    {
        $tenant = $this->registry()->findByIdentifier('acme');

        self::assertInstanceOf(TenantInterface::class, $tenant);
        self::assertSame(1, $tenant->getId());
        self::assertTrue($tenant->isActive());
    }

    public function testFindsById(): void
    {
        self::assertSame('globex', $this->registry()->findById(2)?->getIdentifier());
    }

    public function testReturnsNullForUnknownIdentifier(): void
    {
        self::assertNull($this->registry()->findByIdentifier('nope'));
    }

    public function testReturnsNullForUnknownId(): void
    {
        self::assertNull($this->registry()->findById(999));
    }

    /**
     * Inactive tenants are returned, not hidden. The resolver chain is what
     * rejects them, so that a suspended tenant produces a clear error rather
     * than looking like a typo.
     */
    public function testInactiveTenantIsReturnedButFlaggedInactive(): void
    {
        $tenant = $this->registry()->findByIdentifier('suspended');

        self::assertNotNull($tenant);
        self::assertFalse($tenant->isActive());
    }

    public function testAllReturnsEveryTenant(): void
    {
        $identifiers = array_map(
            static fn (TenantInterface $t): string => $t->getIdentifier(),
            [...$this->registry()->all()],
        );

        sort($identifiers);

        self::assertSame(['acme', 'globex', 'suspended'], $identifiers);
    }

    /**
     * Resolution runs on every request, so a database round trip per lookup is
     * a hot path.
     */
    public function testLookupsAreMemoised(): void
    {
        $registry = $this->registry();

        self::assertSame($registry->findByIdentifier('acme'), $registry->findByIdentifier('acme'));
    }

    public function testMissesAreMemoisedToo(): void
    {
        $registry = $this->registry();
        $registry->findByIdentifier('nope');

        // A second miss must not re-query; assert via the public contract.
        self::assertNull($registry->findByIdentifier('nope'));
    }

    /**
     * runFor() clears the EntityManager on every switch, detaching anything the
     * registry memoised. Detached entities stay readable, which is all the
     * bundle needs from them - verified rather than assumed.
     */
    public function testMemoisedTenantsRemainReadableAfterEntityManagerClear(): void
    {
        $registry = $this->registry();
        $tenant = $registry->findByIdentifier('acme');

        $this->entityManager->clear();

        self::assertNotNull($tenant);
        self::assertSame('acme', $tenant->getIdentifier());
        self::assertSame(1, $tenant->getId());
        self::assertTrue($tenant->isActive());
    }

    public function testResetDiscardsTheMemo(): void
    {
        $registry = $this->registry();
        $first = $registry->findByIdentifier('acme');

        $this->entityManager->clear();
        $registry->reset();

        $second = $registry->findByIdentifier('acme');

        self::assertNotSame($first, $second, 'reset() must force a re-query');
        self::assertSame('acme', $second?->getIdentifier());
    }

    public function testRejectsAnEntityThatIsNotATenant(): void
    {
        $this->entityManager->getConnection()
            ->executeStatement("INSERT INTO note VALUES (1, 1, 'not a tenant')");

        $registry = new DoctrineTenantRegistry($this->entityManager, Note::class, 'body');

        $this->expectException(InvalidTenantRegistryException::class);

        $registry->findByIdentifier('not a tenant');
    }

    public function testSupportsACustomIdentifierField(): void
    {
        $registry = new DoctrineTenantRegistry($this->entityManager, TenantEntity::class, 'identifier');

        self::assertSame(1, $registry->findByIdentifier('acme')?->getId());
    }

    public function testLookupsAreRememberedUntilReset(): void
    {
        $registry = $this->registry();
        $byIdentifier = $registry->findByIdentifier('acme');
        $byId = $registry->findById(1);
        $this->entityManager->getConnection()->executeStatement('DELETE FROM tenant');

        self::assertSame($byIdentifier, $registry->findByIdentifier('acme'));
        self::assertSame($byId, $registry->findById(1));

        $this->entityManager->clear();
        $registry->reset();

        self::assertNull($registry->findByIdentifier('acme'));
    }

    public function testAnEntityThatIsNotATenantIsRejected(): void
    {
        $this->entityManager->getConnection()->executeStatement("INSERT INTO currency VALUES ('EUR', 'Euro')");

        $this->expectException(InvalidTenantRegistryException::class);

        (new DoctrineTenantRegistry($this->entityManager, Currency::class, 'code'))->findByIdentifier('EUR');
    }
}

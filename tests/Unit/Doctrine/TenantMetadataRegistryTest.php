<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Unit\Doctrine;

use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantAware;
use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantShared;
use Feroz\MultiTenancyBundle\Doctrine\TenantMapping;
use Feroz\MultiTenancyBundle\Doctrine\TenantMetadata;
use Feroz\MultiTenancyBundle\Doctrine\TenantMetadataRegistry;
use Feroz\MultiTenancyBundle\Doctrine\UnmarkedEntityPolicy;
use Feroz\MultiTenancyBundle\Exception\UnmarkedEntityException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TenantMetadata::class)]
#[CoversClass(TenantAware::class)]
#[CoversClass(TenantShared::class)]
#[CoversClass(UnmarkedEntityException::class)]
#[CoversClass(TenantMetadataRegistry::class)]
final class TenantMetadataRegistryTest extends TestCase
{
    public function testResolvesTenantAwareEntity(): void
    {
        $metadata = (new TenantMetadataRegistry())->for(AwareEntity::class);

        self::assertTrue($metadata->isAware());
        self::assertSame('tenantId', $metadata->requireField());
    }

    public function testHonoursACustomFieldName(): void
    {
        $metadata = (new TenantMetadataRegistry())->for(CustomFieldEntity::class);

        self::assertSame('ownerId', $metadata->requireField());
    }

    public function testReadingSharedRowsIsOptInAndInherited(): void
    {
        $registry = new TenantMetadataRegistry();

        self::assertFalse($registry->for(AwareEntity::class)->readShared);
        self::assertTrue($registry->for(ReadsSharedEntity::class)->readShared);
        self::assertTrue($registry->for(ReadsSharedChildEntity::class)->readShared);
    }

    public function testResolvesSharedEntity(): void
    {
        $metadata = (new TenantMetadataRegistry())->for(SharedEntity::class);

        self::assertFalse($metadata->isAware());
        self::assertSame(TenantMapping::Shared, $metadata->mapping);
    }

    /**
     * The safe default. An unmarked entity would be readable by every tenant,
     * so it is a configuration error rather than a silent pass-through.
     */
    public function testStrictPolicyRejectsUnmarkedEntity(): void
    {
        $this->expectException(UnmarkedEntityException::class);

        (new TenantMetadataRegistry())->for(UnmarkedEntity::class);
    }

    public function testAllowPolicyPermitsUnmarkedEntity(): void
    {
        $registry = new TenantMetadataRegistry(UnmarkedEntityPolicy::Allow);

        self::assertSame(TenantMapping::Unmarked, $registry->for(UnmarkedEntity::class)->mapping);
    }

    public function testConflictingAttributesAreRejected(): void
    {
        $this->expectException(UnmarkedEntityException::class);

        (new TenantMetadataRegistry())->for(ConflictedEntity::class);
    }

    /**
     * Doctrine inheritance must not become an escape hatch: a subclass of a
     * tenant-aware entity is still tenant-aware.
     */
    public function testMarkingIsInheritedFromParent(): void
    {
        $metadata = (new TenantMetadataRegistry())->for(ChildOfAware::class);

        self::assertTrue($metadata->isAware());
        self::assertSame('tenantId', $metadata->requireField());
    }

    public function testResultsAreMemoised(): void
    {
        $registry = new TenantMetadataRegistry();

        self::assertSame($registry->for(AwareEntity::class), $registry->for(AwareEntity::class));
    }

    public function testRequireFieldThrowsForNonAwareMetadata(): void
    {
        $metadata = (new TenantMetadataRegistry())->for(SharedEntity::class);

        $this->expectException(\LogicException::class);

        $metadata->requireField();
    }
}

#[TenantAware]
class AwareEntity
{
}

#[TenantAware(readShared: true)]
class ReadsSharedEntity
{
}

final class ReadsSharedChildEntity extends ReadsSharedEntity
{
}

#[TenantAware(field: 'ownerId')]
class CustomFieldEntity
{
}

#[TenantShared]
class SharedEntity
{
}

class UnmarkedEntity
{
}

#[TenantAware]
#[TenantShared]
class ConflictedEntity
{
}

class ChildOfAware extends AwareEntity
{
}

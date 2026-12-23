<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Doctrine\Filter;

use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Filter\SQLFilter;
use Feroz\MultiTenancyBundle\Doctrine\TenantMetadataRegistry;
use Feroz\MultiTenancyBundle\Exception\MisconfiguredFilterException;
use Feroz\MultiTenancyBundle\Exception\NoTenantResolvedException;

/**
 * Refuses to read a #[TenantAware] entity while no tenant is active.
 *
 * Doctrine constructs filter instances itself and FilterCollection::disable()
 * throws the instance away, so per-instance injection does not survive an
 * enable/disable cycle. The registry is therefore held statically, shared by
 * every tenant filter, and set by the bundle.
 *
 * Extend this to bring your own filter, and declare it in doctrine.yaml under
 * the name set in doctrine.filter_name.
 */
abstract class AbstractTenantFilter extends SQLFilter
{
    public const string PARAMETER = 'tenant_id';

    /**
     * Id of the tenant whose rows every tenant may read. Unset when nothing is
     * shared.
     */
    public const string SHARED_OWNER_PARAMETER = 'shared_owner_id';

    private static ?TenantMetadataRegistry $registry = null;

    public static function setMetadataRegistry(TenantMetadataRegistry $registry): void
    {
        self::$registry = $registry;
    }

    /**
     * @internal for tests
     */
    public static function resetMetadataRegistry(): void
    {
        self::$registry = null;
    }

    final public function addFilterConstraint(ClassMetadata $targetEntity, string $targetTableAlias): string
    {
        // Fail closed. Returning '' would silently emit an unfiltered query -
        // the exact failure this filter exists to prevent.
        $registry = self::$registry
            ?? throw MisconfiguredFilterException::missingMetadataRegistry(static::class);

        $metadata = $registry->for($targetEntity->getName());

        if (!$metadata->isAware()) {
            return '';
        }

        if (!$this->hasParameter(self::PARAMETER)) {
            throw NoTenantResolvedException::forEntity($targetEntity->getName());
        }

        return $this->constrain($targetEntity, $targetTableAlias, $metadata->requireField());
    }

    /**
     * Whether the active tenant also reads the shared owner's rows of this
     * entity. A filter that never asks keeps every entity private.
     *
     * @param ClassMetadata<object> $targetEntity
     */
    final protected function readsSharedRows(ClassMetadata $targetEntity): bool
    {
        return $this->hasParameter(self::SHARED_OWNER_PARAMETER)
            && true === self::$registry?->for($targetEntity->getName())->readShared;
    }

    /**
     * Called only for a tenant-aware entity while a tenant is active.
     *
     * @param ClassMetadata<object> $targetEntity
     */
    abstract protected function constrain(
        ClassMetadata $targetEntity,
        string $targetTableAlias,
        string $tenantField,
    ): string;
}

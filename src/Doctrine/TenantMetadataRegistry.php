<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Doctrine;

use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantAware;
use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantShared;
use Feroz\MultiTenancyBundle\Exception\UnmarkedEntityException;

/**
 * Resolves tenant metadata per entity class, once.
 *
 * addFilterConstraint() runs for every entity in every query, so reflecting on
 * each call is measurably hot. Results are memoised here; a compiler pass can
 * prime the whole map at build time.
 */
final class TenantMetadataRegistry
{
    /** @var array<class-string, TenantMetadata> */
    private array $cache = [];

    public function __construct(
        private readonly UnmarkedEntityPolicy $policy = UnmarkedEntityPolicy::Strict,
    ) {
    }

    /**
     * @param class-string $className
     *
     * @throws UnmarkedEntityException under the strict policy
     */
    public function for(string $className): TenantMetadata
    {
        return $this->cache[$className] ??= $this->resolve($className);
    }

    /**
     * @param class-string $className
     */
    private function resolve(string $className): TenantMetadata
    {
        $reflection = new \ReflectionClass($className);

        $aware = $reflection->getAttributes(TenantAware::class)[0] ?? null;
        $shared = $reflection->getAttributes(TenantShared::class)[0] ?? null;

        if (null !== $aware && null !== $shared) {
            throw UnmarkedEntityException::conflictingAttributes($className);
        }

        if (null !== $shared) {
            return TenantMetadata::shared();
        }

        if (null !== $aware) {
            $attribute = $aware->newInstance();

            return TenantMetadata::aware($attribute->field, $attribute->readShared);
        }

        // Inherited marking: a subclass of a marked entity stays marked.
        $parent = $reflection->getParentClass();

        if (false !== $parent) {
            return $this->for($parent->getName());
        }

        return match ($this->policy) {
            UnmarkedEntityPolicy::Strict => throw UnmarkedEntityException::forClass($className),
            UnmarkedEntityPolicy::Allow => TenantMetadata::unmarked(),
        };
    }
}

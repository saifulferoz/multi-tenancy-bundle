<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Doctrine\Filter;

use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Filter\SQLFilter;
use Feroz\MultiTenancyBundle\Doctrine\TenantMetadataRegistry;
use Feroz\MultiTenancyBundle\Exception\MisconfiguredFilterException;

/**
 * Constrains reads on #[TenantAware] entities to the active tenant.
 *
 * SQL-level only. A read answered from the identity map issues no SQL and is
 * therefore unfiltered, which is why TenantContext::runFor() clears the
 * EntityManager around every switch. Raw DBAL bypasses this entirely.
 *
 * Doctrine constructs filter instances itself and FilterCollection::disable()
 * throws the instance away, so per-instance injection does not survive an
 * enable/disable cycle. The registry is therefore held statically and set once
 * at boot by the bundle extension.
 */
final class TenantFilter extends SQLFilter
{
    public const string PARAMETER = 'tenant_id';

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

    public function addFilterConstraint(ClassMetadata $targetEntity, string $targetTableAlias): string
    {
        // Fail closed. Returning '' would silently emit an unfiltered query -
        // the exact failure this filter exists to prevent.
        $registry = self::$registry
            ?? throw MisconfiguredFilterException::missingMetadataRegistry(self::class);

        $metadata = $registry->for($targetEntity->getName());

        if (!$metadata->isAware()) {
            return '';
        }

        $field = $metadata->requireField();

        if (!$targetEntity->hasField($field)) {
            throw MisconfiguredFilterException::missingTenantField(
                $targetEntity->getName(),
                $field,
            );
        }

        // getParameter() returns an already-quoted, escaped value.
        return sprintf(
            '%s.%s = %s',
            $targetTableAlias,
            $targetEntity->getColumnName($field),
            $this->getParameter(self::PARAMETER),
        );
    }
}

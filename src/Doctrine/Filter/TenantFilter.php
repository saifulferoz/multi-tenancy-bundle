<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Doctrine\Filter;

use Doctrine\ORM\Mapping\ClassMetadata;
use Feroz\MultiTenancyBundle\Exception\MisconfiguredFilterException;

/**
 * Constrains reads on #[TenantAware] entities to the active tenant.
 *
 * SQL-level only. A read answered from the identity map issues no SQL and is
 * therefore unfiltered, which is why TenantContext::runFor() clears the
 * EntityManager around every switch. Raw DBAL bypasses this entirely.
 */
final class TenantFilter extends AbstractTenantFilter
{
    protected function constrain(ClassMetadata $targetEntity, string $targetTableAlias, string $tenantField): string
    {
        if (!$targetEntity->hasField($tenantField)) {
            throw MisconfiguredFilterException::missingTenantField($targetEntity->getName(), $tenantField);
        }

        $column = $targetTableAlias.'.'.$targetEntity->getColumnName($tenantField);

        // getParameter() returns an already-quoted, escaped value.
        if ($this->readsSharedRows($targetEntity)) {
            return \sprintf(
                '%s IN (%s, %s)',
                $column,
                $this->getParameter(self::PARAMETER),
                $this->getParameter(self::SHARED_OWNER_PARAMETER),
            );
        }

        return \sprintf('%s = %s', $column, $this->getParameter(self::PARAMETER));
    }
}

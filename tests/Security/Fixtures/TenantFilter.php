<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security\Fixtures;

use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Filter\SQLFilter;

/**
 * Minimal stand-in for the Phase 3 discriminator filter, sufficient to prove
 * that filters are SQL-level only and therefore bypassed by the identity map.
 */
final class TenantFilter extends SQLFilter
{
    public const string PARAMETER = 'tenant_id';

    public function addFilterConstraint(ClassMetadata $targetEntity, string $targetTableAlias): string
    {
        if (!$targetEntity->hasField('tenantId')) {
            return '';
        }

        // getParameter() returns an already-quoted value; do not re-quote.
        return \sprintf(
            '%s.%s = %s',
            $targetTableAlias,
            $targetEntity->getColumnName('tenantId'),
            $this->getParameter(self::PARAMETER),
        );
    }
}

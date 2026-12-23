<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Doctrine\Filter;

use Doctrine\ORM\Mapping\ClassMetadata;

/**
 * The filter for one database per tenant.
 *
 * The database is the boundary, so there is nothing to add to the SQL and
 * entities need no tenant column. What remains is refusing to read them with no
 * tenant active, when the default database would answer.
 */
final class TenantDatabaseFilter extends AbstractTenantFilter
{
    protected function constrain(ClassMetadata $targetEntity, string $targetTableAlias, string $tenantField): string
    {
        return '';
    }
}

<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Audit;

use Doctrine\ORM\Mapping as ORM;
use Feroz\MultiTenancyBundle\Doctrine\Attribute\TenantAware;

/**
 * Marked, but with no tenant column to filter on.
 */
#[ORM\Entity]
#[ORM\Table(name: 'audit_missing_field')]
#[TenantAware]
class MissingTenantField extends AuditedBase
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    public int $id = 0;
}

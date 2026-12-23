<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Audit;

use Doctrine\ORM\Mapping as ORM;

#[ORM\MappedSuperclass]
abstract class AuditedBase
{
    #[ORM\Column(type: 'string')]
    public string $note = '';
}

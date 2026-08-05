<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Doctrine\Audit;

final readonly class AuditFinding
{
    public function __construct(
        public AuditSeverity $severity,
        public string $entityClass,
        public string $summary,
        public string $detail,
    ) {
    }
}

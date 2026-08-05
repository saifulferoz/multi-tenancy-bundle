<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Doctrine\Audit;

enum AuditSeverity: string
{
    /**
     * A cross-tenant data problem: the schema permits one tenant's data to
     * collide with, or be reachable from, another's.
     */
    case Error = 'error';

    /**
     * Worth looking at, but defensible depending on the application.
     */
    case Warning = 'warning';
}

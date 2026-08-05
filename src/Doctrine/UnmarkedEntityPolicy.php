<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Doctrine;

enum UnmarkedEntityPolicy: string
{
    /**
     * Default. An entity carrying neither attribute is a configuration error.
     * Silently leaving an entity unfiltered is how tenant leaks ship, so the
     * safe default is to refuse.
     */
    case Strict = 'strict';

    /**
     * Treat unmarked entities as shared. For incremental adoption on an
     * existing codebase; every unmarked entity is readable by every tenant.
     */
    case Allow = 'allow';
}

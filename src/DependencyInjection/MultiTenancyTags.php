<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\DependencyInjection;

/**
 * Service tags, in their own class so the extension and the compiler passes can
 * share them without importing one another.
 */
final class MultiTenancyTags
{
    public const string RESOLVER = 'multi_tenancy.resolver';
}

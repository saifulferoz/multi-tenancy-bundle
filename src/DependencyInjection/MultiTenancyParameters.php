<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\DependencyInjection;

/**
 * Settings the extension hands to the compiler passes, which are the first
 * point where other bundles' services can be seen.
 *
 * The leading dot marks them as build-time only: Symfony drops them from the
 * compiled container.
 *
 * @internal
 */
final class MultiTenancyParameters
{
    public const string FILTER_CLASS = '.multi_tenancy.filter_class';
    public const string FILTER_NAME = '.multi_tenancy.filter_name';
    public const string MESSENGER_BUSES = '.multi_tenancy.messenger_buses';
    public const string REGISTRY_ENTITY_MANAGER = '.multi_tenancy.registry_entity_manager';
}

<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tenant;

/**
 * Deliberately minimal. Storage-specific concerns (database URL, schema name)
 * live in TenantConfigurationProviderInterface so consumers are not forced to
 * model concepts their isolation strategy does not use.
 */
interface TenantInterface
{
    public function getId(): string|int;

    /**
     * Stable, URL-safe slug used by the subdomain/header/path resolvers.
     */
    public function getIdentifier(): string;

    /**
     * Every strategy must refuse a suspended tenant; leaving this to userland
     * means somebody forgets.
     */
    public function isActive(): bool;
}

<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tenant\Registry;

use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

interface TenantRegistryInterface
{
    public function findByIdentifier(string $identifier): ?TenantInterface;

    public function findById(string|int $id): ?TenantInterface;

    /**
     * @return iterable<TenantInterface>
     */
    public function all(): iterable;
}

<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tenant\Registry;

use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

final class InMemoryTenantRegistry implements TenantRegistryInterface
{
    /** @var array<string, TenantInterface> */
    private array $byIdentifier = [];

    /**
     * @param iterable<TenantInterface> $tenants
     */
    public function __construct(iterable $tenants = [])
    {
        foreach ($tenants as $tenant) {
            $this->byIdentifier[$tenant->getIdentifier()] = $tenant;
        }
    }

    public function findByIdentifier(string $identifier): ?TenantInterface
    {
        return $this->byIdentifier[$identifier] ?? null;
    }

    public function findById(string|int $id): ?TenantInterface
    {
        foreach ($this->byIdentifier as $tenant) {
            if ((string) $tenant->getId() === (string) $id) {
                return $tenant;
            }
        }

        return null;
    }

    public function all(): iterable
    {
        return array_values($this->byIdentifier);
    }
}

<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tenant\Registry;

use Doctrine\ORM\EntityManagerInterface;
use Feroz\MultiTenancyBundle\Exception\InvalidTenantRegistryException;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

/**
 * Loads tenants from a Doctrine entity.
 *
 * The tenant entity must be #[TenantShared]: it is looked up *before* a tenant
 * is known, so filtering it by tenant would be circular. Resolution also runs
 * at kernel.request priority 24 on every request, so results are memoised per
 * request - a database round trip per lookup is a hot path.
 *
 * Not generic over the entity type: the class name arrives from configuration
 * as a plain string, so the TenantInterface guarantee cannot be static. It is
 * enforced at runtime instead, in assertTenant().
 */
final class DoctrineTenantRegistry implements TenantRegistryInterface
{
    /** @var array<string, TenantInterface|null> */
    private array $byIdentifier = [];

    /** @var array<string, TenantInterface|null> */
    private array $byId = [];

    private bool $allLoaded = false;

    /**
     * @param class-string $entityClass must implement TenantInterface; checked on load
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly string $entityClass,
        private readonly string $identifierField = 'identifier',
    ) {
    }

    public function findByIdentifier(string $identifier): ?TenantInterface
    {
        if (\array_key_exists($identifier, $this->byIdentifier)) {
            return $this->byIdentifier[$identifier];
        }

        $tenant = $this->entityManager
            ->getRepository($this->entityClass)
            ->findOneBy([$this->identifierField => $identifier]);

        return $this->byIdentifier[$identifier] = $this->assertTenant($tenant);
    }

    public function findById(string|int $id): ?TenantInterface
    {
        $key = (string) $id;

        if (\array_key_exists($key, $this->byId)) {
            return $this->byId[$key];
        }

        $tenant = $this->entityManager->getRepository($this->entityClass)->find($id);

        return $this->byId[$key] = $this->assertTenant($tenant);
    }

    public function all(): iterable
    {
        if (!$this->allLoaded) {
            foreach ($this->entityManager->getRepository($this->entityClass)->findAll() as $entity) {
                $tenant = $this->assertTenant($entity);

                if (null === $tenant) {
                    continue;
                }

                $this->byIdentifier[$tenant->getIdentifier()] = $tenant;
                $this->byId[(string) $tenant->getId()] = $tenant;
            }

            $this->allLoaded = true;
        }

        return array_values(array_filter($this->byIdentifier));
    }

    /**
     * Discards the memo. Required after a tenant switch, because
     * EntityManager::clear() detaches everything held here.
     */
    public function reset(): void
    {
        $this->byIdentifier = [];
        $this->byId = [];
        $this->allLoaded = false;
    }

    private function assertTenant(?object $entity): ?TenantInterface
    {
        if (null === $entity) {
            return null;
        }

        if (!$entity instanceof TenantInterface) {
            throw InvalidTenantRegistryException::notATenant($this->entityClass, $entity::class);
        }

        return $entity;
    }
}

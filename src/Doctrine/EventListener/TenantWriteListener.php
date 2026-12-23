<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Doctrine\EventListener;

use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\UnitOfWork;
use Feroz\MultiTenancyBundle\Doctrine\TenantMetadataRegistry;
use Feroz\MultiTenancyBundle\Exception\CrossTenantWriteException;
use Feroz\MultiTenancyBundle\Exception\MisconfiguredFilterException;
use Feroz\MultiTenancyBundle\Tenant\TenantContextInterface;
use Psr\Log\LoggerInterface;

/**
 * Write-side tenant enforcement.
 *
 * The Doctrine SQL filter is read-side only, so writes need their own guard.
 * Everything happens in onFlush rather than prePersist because onFlush is the
 * single choke point that sees inserts, updates and deletions alike.
 *
 * Updates matter as much as inserts: an entity loaded under one tenant and
 * flushed under another writes across the tenant boundary. That is the failure
 * mode probed for the multi-database strategy, where a correct connection
 * swap still corrupted the wrong database.
 */
final class TenantWriteListener
{
    public function __construct(
        private readonly TenantContextInterface $tenantContext,
        private readonly TenantMetadataRegistry $metadata,
        private readonly ?LoggerInterface $logger = null,
        // With one database per tenant the connection decides where a write
        // lands, so entities may leave the tenant column out.
        private readonly bool $requireTenantColumn = true,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $entityManager = $args->getObjectManager();
        $unitOfWork = $entityManager->getUnitOfWork();

        foreach ($unitOfWork->getScheduledEntityInsertions() as $entity) {
            $this->assignOrVerify($entity, $unitOfWork, $entityManager->getClassMetadata($entity::class));
        }

        // An update or a delete must never cross tenants either. Without this,
        // an entity reachable through a stale identity map can be mutated and
        // written into the active tenant's scope.
        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            $this->verifyOwnership($entity, $entityManager->getClassMetadata($entity::class));
        }

        foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
            $this->verifyOwnership($entity, $entityManager->getClassMetadata($entity::class));
        }
    }

    /**
     * @param ClassMetadata<object> $classMetadata
     */
    private function assignOrVerify(object $entity, UnitOfWork $unitOfWork, ClassMetadata $classMetadata): void
    {
        $metadata = $this->metadata->for($entity::class);

        if (!$metadata->isAware()) {
            return;
        }

        $field = $metadata->requireField();

        if (!$this->hasTenantColumn($classMetadata, $field)) {
            return;
        }

        $current = $classMetadata->getFieldValue($entity, $field);

        if (null === $current) {
            $classMetadata->setFieldValue($entity, $field, $this->activeTenantId($entity::class));
            // The changeset was computed before this listener ran; without a
            // recompute the assignment is dropped from the INSERT.
            $unitOfWork->recomputeSingleEntityChangeSet($classMetadata, $entity);

            return;
        }

        $this->assertMatchesActiveTenant($entity::class, $current);
    }

    /**
     * @param ClassMetadata<object> $classMetadata
     */
    private function verifyOwnership(object $entity, ClassMetadata $classMetadata): void
    {
        $metadata = $this->metadata->for($entity::class);

        if (!$metadata->isAware()) {
            return;
        }

        $field = $metadata->requireField();

        if (!$this->hasTenantColumn($classMetadata, $field)) {
            return;
        }

        $value = $classMetadata->getFieldValue($entity, $field);

        if (null === $value) {
            throw CrossTenantWriteException::withoutActiveTenant($entity::class);
        }

        $this->assertMatchesActiveTenant($entity::class, $value);
    }

    /**
     * @param ClassMetadata<object> $classMetadata
     *
     * @return bool false when the entity has no tenant column and needs none
     */
    private function hasTenantColumn(ClassMetadata $classMetadata, string $field): bool
    {
        if ($classMetadata->hasField($field)) {
            return true;
        }

        if ($this->requireTenantColumn) {
            throw MisconfiguredFilterException::missingTenantField($classMetadata->getName(), $field);
        }

        // Nothing to compare, but the write still needs a tenant: without one
        // it would land in the default database.
        $this->activeTenantId($classMetadata->getName());

        return false;
    }

    private function activeTenantId(string $className): string|int
    {
        if (!$this->tenantContext->hasTenant()) {
            $this->logger?->critical('Tenant-aware entity flushed with no active tenant.', [
                'entity' => $className,
            ]);

            throw CrossTenantWriteException::withoutActiveTenant($className);
        }

        return $this->tenantContext->getTenant()->getId();
    }

    private function assertMatchesActiveTenant(string $className, mixed $value): void
    {
        $active = $this->activeTenantId($className);

        // Loose comparison on purpose: a tenant id may arrive as an int from
        // the entity and a numeric string from the token or registry.
        if (!\is_scalar($value) || (string) $value !== (string) $active) {
            $entityTenant = \is_scalar($value) ? (string) $value : get_debug_type($value);

            $this->logger?->critical('Cross-tenant write blocked.', [
                'entity' => $className,
                'entity_tenant' => $entityTenant,
                'active_tenant' => (string) $active,
            ]);

            throw CrossTenantWriteException::forEntity($className, $entityTenant, $active);
        }
    }
}

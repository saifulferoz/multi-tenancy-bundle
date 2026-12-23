<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Doctrine\Audit;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Feroz\MultiTenancyBundle\Doctrine\TenantMetadataRegistry;
use Feroz\MultiTenancyBundle\Exception\UnmarkedEntityException;

/**
 * Reports schema-level tenancy problems the runtime filter cannot catch.
 *
 * The discriminator filter is application-level: it constrains reads, but says
 * nothing about whether the schema permits two tenants to collide. The classic
 * case is a UNIQUE(slug) that should be UNIQUE(tenant_id, slug) - correct for
 * every query, and fine right up until two tenants pick the same slug, at which
 * point one of them simply cannot save.
 *
 * Audits ORM mapping metadata rather than a live database, so it runs in CI
 * without a provisioned schema, and reports per entity rather than per table.
 */
final class TenantSchemaAuditor
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TenantMetadataRegistry $metadata,
        // With one database per tenant, tenants share no table: a tenant column
        // is optional and a plain unique key cannot clash across tenants.
        private readonly bool $tenantsShareTables = true,
    ) {
    }

    /**
     * @return list<AuditFinding>
     */
    public function audit(): array
    {
        $findings = [];

        foreach ($this->entityManager->getMetadataFactory()->getAllMetadata() as $class) {
            if ($class->isMappedSuperclass) {
                continue;
            }

            array_push($findings, ...$this->auditEntity($class));
        }

        return $findings;
    }

    /**
     * @param ClassMetadata<object> $class
     *
     * @return list<AuditFinding>
     */
    private function auditEntity(ClassMetadata $class): array
    {
        try {
            $tenantMetadata = $this->metadata->for($class->getName());
        } catch (UnmarkedEntityException $e) {
            // Under the strict policy this is already fatal at runtime, but the
            // audit should report it rather than abort the whole run.
            return [new AuditFinding(
                AuditSeverity::Error,
                $class->getName(),
                'Entity is neither #[TenantAware] nor #[TenantShared]',
                $e->getMessage(),
            )];
        }

        if (!$tenantMetadata->isAware()) {
            return $this->auditSharedEntity($class);
        }

        if (!$this->tenantsShareTables) {
            return $this->auditAssociations($class);
        }

        $field = $tenantMetadata->requireField();

        if (!$class->hasField($field)) {
            return [new AuditFinding(
                AuditSeverity::Error,
                $class->getName(),
                \sprintf('Tenant field "%s" is not mapped', $field),
                \sprintf(
                    'The entity is #[TenantAware] but has no mapped field "%s", so the filter cannot '
                    .'constrain it. Add the field or point the attribute at the right one.',
                    $field,
                ),
            )];
        }

        return [
            ...$this->auditUniqueConstraints($class, $field),
            ...$this->auditAssociations($class),
        ];
    }

    /**
     * A unique constraint that omits the tenant column is global. Every query
     * looks correct; the failure only appears when a second tenant picks a
     * value the first already used.
     *
     * @param ClassMetadata<object> $class
     *
     * @return list<AuditFinding>
     */
    private function auditUniqueConstraints(ClassMetadata $class, string $tenantField): array
    {
        $tenantColumn = $class->getColumnName($tenantField);
        $findings = [];

        foreach ($class->fieldMappings as $fieldName => $mapping) {
            if (true !== ($mapping->unique ?? false)) {
                continue;
            }

            if ($fieldName === $tenantField) {
                continue;
            }

            $findings[] = new AuditFinding(
                AuditSeverity::Error,
                $class->getName(),
                \sprintf('Field "%s" is globally unique', $fieldName),
                \sprintf(
                    'unique: true on a tenant-aware entity makes "%s" unique across every tenant, so '
                    .'the second tenant to use a value cannot save. Replace it with a composite '
                    .'#[ORM\UniqueConstraint(columns: ["%s", "%s"])].',
                    $mapping->columnName ?? $fieldName,
                    $tenantColumn,
                    $mapping->columnName ?? $fieldName,
                ),
            );
        }

        /** @var array<string, array{columns?: list<string>, fields?: list<string>}> $uniqueConstraints */
        $uniqueConstraints = $class->table['uniqueConstraints'] ?? [];

        foreach ($uniqueConstraints as $name => $constraint) {
            // A constraint names either columns or properties, never both.
            $columns = $constraint['columns'] ?? array_map($class->getColumnName(...), $constraint['fields'] ?? []);

            if (\in_array($tenantColumn, $columns, true)) {
                continue;
            }

            $findings[] = new AuditFinding(
                AuditSeverity::Error,
                $class->getName(),
                \sprintf('Unique constraint "%s" omits the tenant column', (string) $name),
                \sprintf(
                    'UNIQUE(%s) applies across every tenant. Add "%s" to make it UNIQUE(%s, %s).',
                    implode(', ', $columns),
                    $tenantColumn,
                    $tenantColumn,
                    implode(', ', $columns),
                ),
            );
        }

        return $findings;
    }

    /**
     * A tenant-aware entity pointing at a shared one is normal. The reverse -
     * shared data referencing one tenant's row - means the "global" table is
     * not global at all.
     *
     * @param ClassMetadata<object> $class
     *
     * @return list<AuditFinding>
     */
    private function auditAssociations(ClassMetadata $class): array
    {
        $findings = [];

        foreach ($class->associationMappings as $name => $mapping) {
            $target = $mapping->targetEntity;

            try {
                $targetMetadata = $this->metadata->for($target);
            } catch (UnmarkedEntityException) {
                // Reported when the target itself is audited.
                continue;
            }

            if ($targetMetadata->isAware()) {
                continue;
            }

            $findings[] = new AuditFinding(
                AuditSeverity::Warning,
                $class->getName(),
                \sprintf('Association "%s" points at shared entity %s', $name, $target),
                \sprintf(
                    'Tenant-aware entities referencing shared data is usually correct. Confirm that '
                    .'%s really is global: if any tenant can modify it, the change is visible to all.',
                    $target,
                ),
            );
        }

        return $findings;
    }

    /**
     * @param ClassMetadata<object> $class
     *
     * @return list<AuditFinding>
     */
    private function auditSharedEntity(ClassMetadata $class): array
    {
        $findings = [];

        foreach ($class->associationMappings as $name => $mapping) {
            try {
                $targetMetadata = $this->metadata->for($mapping->targetEntity);
            } catch (UnmarkedEntityException) {
                continue;
            }

            if (!$targetMetadata->isAware()) {
                continue;
            }

            $findings[] = new AuditFinding(
                AuditSeverity::Error,
                $class->getName(),
                \sprintf('Shared entity references tenant-owned %s', $mapping->targetEntity),
                \sprintf(
                    'Association "%s" points from #[TenantShared] data at a tenant-owned entity, so '
                    .'the shared row belongs to one tenant in practice and is reachable from every '
                    .'other. Either mark this entity #[TenantAware] or drop the association.',
                    $name,
                ),
            );
        }

        return $findings;
    }
}

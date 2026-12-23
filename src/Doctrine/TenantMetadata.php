<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Doctrine;

/**
 * How a single entity class relates to tenancy. Resolved once and cached.
 */
final readonly class TenantMetadata
{
    private function __construct(
        public TenantMapping $mapping,
        public ?string $field = null,
        public bool $readShared = false,
    ) {
    }

    public static function aware(string $field, bool $readShared = false): self
    {
        return new self(TenantMapping::Aware, $field, $readShared);
    }

    public static function shared(): self
    {
        return new self(TenantMapping::Shared);
    }

    public static function unmarked(): self
    {
        return new self(TenantMapping::Unmarked);
    }

    public function isAware(): bool
    {
        return TenantMapping::Aware === $this->mapping;
    }

    /**
     * @throws \LogicException when the entity is not tenant-aware
     */
    public function requireField(): string
    {
        return $this->field ?? throw new \LogicException('Entity is not tenant-aware; it has no tenant field.');
    }
}

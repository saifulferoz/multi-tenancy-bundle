<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tenant;

use Feroz\MultiTenancyBundle\Exception\InvalidTenantIdentifierException;

/**
 * Immutable value object. Applications may supply their own Doctrine entity
 * implementing TenantInterface instead.
 */
final readonly class Tenant implements TenantInterface
{
    /**
     * Identifiers reach DSN templates and, in the multi-database strategy,
     * CREATE DATABASE. Validation here is a security control, not hygiene.
     */
    public const string IDENTIFIER_PATTERN = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D';

    public function __construct(
        private string|int $id,
        private string $identifier,
        private bool $active = true,
    ) {
        if (1 !== preg_match(self::IDENTIFIER_PATTERN, $identifier)) {
            throw InvalidTenantIdentifierException::forIdentifier($identifier);
        }
    }

    public function getId(): string|int
    {
        return $this->id;
    }

    public function getIdentifier(): string
    {
        return $this->identifier;
    }

    public function isActive(): bool
    {
        return $this->active;
    }
}

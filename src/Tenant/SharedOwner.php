<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tenant;

use Feroz\MultiTenancyBundle\Exception\UnknownTenantException;
use Feroz\MultiTenancyBundle\Tenant\Registry\TenantRegistryInterface;

/**
 * The tenant whose rows every other tenant may read, on entities that opt in
 * with #[TenantAware(readShared: true)].
 *
 * A real tenant rather than an empty tenant column: a row that lost its owner
 * then stays invisible instead of becoming visible to everyone.
 *
 * @internal
 */
final readonly class SharedOwner
{
    /**
     * @param string|null $identifier null or empty when nothing is shared; empty
     *                                so that an environment variable can say so
     */
    public function __construct(
        private TenantRegistryInterface $tenants,
        private ?string $identifier,
    ) {
    }

    /**
     * Whether the owner is active does not matter here. Suspending it stops
     * people working as it; the other tenants still depend on its rows.
     *
     * @throws UnknownTenantException when the configured tenant does not exist
     */
    public function findId(): string|int|null
    {
        if (null === $this->identifier || '' === $this->identifier) {
            return null;
        }

        $owner = $this->tenants->findByIdentifier($this->identifier)
            ?? throw UnknownTenantException::forSharedOwner($this->identifier);

        return $owner->getId();
    }
}

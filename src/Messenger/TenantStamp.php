<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Messenger;

use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * Records which tenant a message was dispatched for.
 *
 * Carries the tenant *identifier*, not the tenant object: stamps are serialised
 * onto the transport, and a Doctrine entity would either fail to serialise or
 * arrive as a stale detached copy. The consumer re-resolves it through the
 * registry, so a tenant deactivated between dispatch and consumption is caught.
 */
final readonly class TenantStamp implements StampInterface
{
    public function __construct(
        public string $tenantIdentifier,
    ) {
    }
}

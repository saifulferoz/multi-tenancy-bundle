<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tenant;

/**
 * Enter/leave for scopes that span two events and cannot be wrapped in a
 * callback, such as kernel.request / kernel.finish_request.
 *
 * Deliberately separate from TenantContextInterface so runFor() remains the
 * default: an unbalanced enter() leaks the tenant into whatever the worker
 * serves next, which runFor()'s finally block makes impossible.
 *
 * @internal for the bundle's own listeners
 */
interface RequestScopedTenantContextInterface
{
    public function enter(TenantInterface $tenant): void;

    /**
     * Safe to call when nothing was entered, so a listener can tear down
     * unconditionally.
     */
    public function leave(): void;
}

<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Isolation;

/**
 * Implemented by a strategy that cannot switch tenant in every state.
 *
 * TenantContext asks before entering a scope, while refusing is still free.
 * Leaving a scope cannot be refused: deactivate() must always complete, or the
 * outer scope would keep running against the inner tenant's data.
 */
interface SwitchGuardInterface
{
    /**
     * @throws \Throwable when entering another tenant now would lose work
     */
    public function assertCanSwitch(): void;
}

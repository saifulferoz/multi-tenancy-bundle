<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tenant;

use Doctrine\ORM\EntityManagerInterface;
use Feroz\MultiTenancyBundle\Exception\InactiveTenantException;
use Feroz\MultiTenancyBundle\Exception\NoTenantResolvedException;
use Feroz\MultiTenancyBundle\Exception\UnflushedChangesException;
use Feroz\MultiTenancyBundle\Isolation\SwitchGuardInterface;
use Feroz\MultiTenancyBundle\Isolation\TenantIsolationStrategyInterface;

/**
 * Owns the tenant stack and, critically, the EntityManager clearing that makes
 * a tenant switch safe.
 *
 * Doctrine's identity map is keyed by class + id, with no notion of a tenant.
 * Row ids collide across tenants by construction. A find() answered from the
 * identity map issues no SQL, so neither the discriminator filter nor a swapped
 * connection applies - a previously loaded entity of another tenant is returned
 * verbatim. Worse, flushing such an entity after a switch writes it into the
 * new tenant's database.
 *
 * clear() is therefore a security control, not an optimisation, and it lives
 * here rather than in the strategies so the ordering is written and tested once.
 */
final class TenantContext implements TenantContextInterface, RequestScopedTenantContextInterface
{
    /** @var list<TenantInterface> */
    private array $stack = [];

    public function __construct(
        private readonly TenantIsolationStrategyInterface $strategy,
        private readonly ?EntityManagerInterface $entityManager = null,
    ) {
    }

    public function getTenant(): TenantInterface
    {
        return $this->getTenantOrNull() ?? throw NoTenantResolvedException::create();
    }

    public function hasTenant(): bool
    {
        return [] !== $this->stack;
    }

    public function getTenantOrNull(): ?TenantInterface
    {
        // The stack is a list, so the top is at count-1. Not array_key_last():
        // it returns null on an empty stack and $this->stack[null] is
        // deprecated as of PHP 8.4.
        $count = \count($this->stack);

        return 0 === $count ? null : $this->stack[$count - 1];
    }

    public function runFor(TenantInterface $tenant, callable $fn): mixed
    {
        if (!$tenant->isActive()) {
            throw InactiveTenantException::forTenant($tenant);
        }

        $this->switchTo($tenant, $this->getTenantOrNull());

        try {
            return $fn();
        } finally {
            $this->leave();
        }
    }

    public function enter(TenantInterface $tenant): void
    {
        if (!$tenant->isActive()) {
            throw InactiveTenantException::forTenant($tenant);
        }

        $this->switchTo($tenant, $this->getTenantOrNull());
    }

    public function leave(): void
    {
        if ([] === $this->stack) {
            return;
        }

        array_pop($this->stack);

        try {
            $this->strategy->deactivate();
        } finally {
            // Runs even when deactivate() reports a problem, or the outer scope
            // would carry on with the inner tenant's entities and isolation.
            // Clearing on the way out matters as much as on the way in: leaving
            // the inner tenant's entities in the identity map leaks them back
            // into the outer tenant's scope.
            $this->clearEntityManager();

            $previous = $this->getTenantOrNull();

            if (null !== $previous) {
                $this->strategy->activate($previous);
            }
        }
    }

    private function switchTo(TenantInterface $tenant, ?TenantInterface $previous): void
    {
        $this->assertNoUnflushedChanges();

        if ($this->strategy instanceof SwitchGuardInterface) {
            $this->strategy->assertCanSwitch();
        }

        if (null !== $previous) {
            $this->strategy->deactivate();
        }

        $this->clearEntityManager();
        $this->stack[] = $tenant;

        try {
            $this->strategy->activate($tenant);
        } catch (\Throwable $e) {
            // Never leave the stack claiming a tenant the strategy failed to
            // activate: callers would read a tenant that isn't really active.
            array_pop($this->stack);

            if (null !== $previous) {
                $this->strategy->activate($previous);
            }

            throw $e;
        }
    }

    private function assertNoUnflushedChanges(): void
    {
        if (null === $this->entityManager) {
            return;
        }

        $unitOfWork = $this->entityManager->getUnitOfWork();
        $pending = \count($unitOfWork->getScheduledEntityInsertions())
            + \count($unitOfWork->getScheduledEntityUpdates())
            + \count($unitOfWork->getScheduledEntityDeletions());

        if ($pending > 0) {
            throw UnflushedChangesException::onTenantSwitch($pending);
        }
    }

    private function clearEntityManager(): void
    {
        $this->entityManager?->clear();
    }
}

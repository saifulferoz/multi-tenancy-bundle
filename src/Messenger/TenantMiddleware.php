<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Messenger;

use Feroz\MultiTenancyBundle\Exception\InactiveTenantException;
use Feroz\MultiTenancyBundle\Exception\NoTenantStampException;
use Feroz\MultiTenancyBundle\Exception\UnknownTenantException;
use Feroz\MultiTenancyBundle\Tenant\Registry\TenantRegistryInterface;
use Feroz\MultiTenancyBundle\Tenant\TenantContextInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Carries the active tenant across the async boundary.
 *
 * On dispatch it stamps the envelope with the current tenant. On consumption it
 * re-establishes that tenant for the duration of the handler.
 *
 * Without this, a handler runs under whatever tenant the worker happened to
 * touch last - which is not merely "no tenant", it is a *plausible-looking*
 * tenant, so the handler reads and writes real data belonging to someone else.
 * That is the same shape as the identity-map leak: silent, and wrong in a way
 * that looks correct.
 *
 * One middleware handles both directions. ReceivedStamp is what distinguishes
 * them: Messenger adds it when a message comes off a transport, so its presence
 * means "consuming", its absence means "dispatching".
 */
final class TenantMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly TenantContextInterface $tenantContext,
        private readonly TenantRegistryInterface $registry,
        private readonly bool $requireStamp = true,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        if (null === $envelope->last(ReceivedStamp::class)) {
            return $stack->next()->handle($this->stampOnDispatch($envelope), $stack);
        }

        return $this->handleReceived($envelope, $stack);
    }

    private function stampOnDispatch(Envelope $envelope): Envelope
    {
        if (null !== $envelope->last(TenantStamp::class)) {
            // Already stamped - an explicit stamp from the caller wins, so a
            // job can be dispatched deliberately for another tenant.
            return $envelope;
        }

        if (!$this->tenantContext->hasTenant()) {
            // Nothing to record. Whether that is acceptable is decided on the
            // consuming side, where the handler would actually touch data.
            return $envelope;
        }

        return $envelope->with(new TenantStamp($this->tenantContext->getTenant()->getIdentifier()));
    }

    private function handleReceived(Envelope $envelope, StackInterface $stack): Envelope
    {
        $stamp = $envelope->last(TenantStamp::class);

        if (!$stamp instanceof TenantStamp) {
            if ($this->requireStamp) {
                throw NoTenantStampException::forMessage($envelope->getMessage()::class);
            }

            $this->logger?->warning('Handling a message with no tenant stamp.', [
                'message' => $envelope->getMessage()::class,
            ]);

            return $stack->next()->handle($envelope, $stack);
        }

        // Re-resolved rather than trusted: the stamp is just an identifier, and
        // a tenant may have been deactivated or removed between dispatch and
        // consumption - queues can be hours deep.
        $tenant = $this->registry->findByIdentifier($stamp->tenantIdentifier);

        if (null === $tenant) {
            throw UnknownTenantException::forIdentifier($stamp->tenantIdentifier);
        }

        if (!$tenant->isActive()) {
            throw InactiveTenantException::forTenant($tenant);
        }

        // runFor() clears the EntityManager on entry and exit, which matters
        // more here than in a request: a long-running worker carries its
        // identity map from one message to the next.
        return $this->tenantContext->runFor(
            $tenant,
            static fn (): Envelope => $stack->next()->handle($envelope, $stack),
        );
    }
}

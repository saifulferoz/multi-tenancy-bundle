<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Resolver;

use Feroz\MultiTenancyBundle\Exception\InactiveTenantException;
use Feroz\MultiTenancyBundle\Tenant\ResolutionContext;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;
use Psr\Log\LoggerInterface;

final class TenantResolverChain implements TenantResolverInterface
{
    /**
     * @param iterable<TenantResolverInterface> $resolvers priority-ordered
     */
    public function __construct(
        private readonly iterable $resolvers,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function resolve(ResolutionContext $context): ?TenantInterface
    {
        foreach ($this->resolvers as $resolver) {
            if (!$resolver->supports($context)) {
                $this->logger?->debug('Tenant resolver declined: unsupported context.', [
                    'resolver' => $resolver::class,
                    'source' => $context->source->name,
                ]);

                continue;
            }

            $tenant = $resolver->resolve($context);

            if (null === $tenant) {
                $this->logger?->debug('Tenant resolver found no tenant.', [
                    'resolver' => $resolver::class,
                ]);

                continue;
            }

            // Deliberately does NOT fall through to the next resolver: doing so
            // would let a suspended tenant be resolved by a lower-priority path.
            if (!$tenant->isActive()) {
                $this->logger?->warning('Resolved tenant is inactive; rejecting request.', [
                    'resolver' => $resolver::class,
                    'tenant' => $tenant->getIdentifier(),
                ]);

                throw InactiveTenantException::forTenant($tenant);
            }

            $this->logger?->debug('Tenant resolved.', [
                'resolver' => $resolver::class,
                'tenant' => $tenant->getIdentifier(),
            ]);

            return $tenant;
        }

        return null;
    }

    public function supports(ResolutionContext $context): bool
    {
        return true;
    }
}

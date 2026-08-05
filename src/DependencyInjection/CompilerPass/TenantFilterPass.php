<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\DependencyInjection\CompilerPass;

use Feroz\MultiTenancyBundle\DependencyInjection\MultiTenancyTags;
use Feroz\MultiTenancyBundle\Doctrine\TenantFilterInitializer;
use Feroz\MultiTenancyBundle\Doctrine\TenantMetadataRegistry;
use Feroz\MultiTenancyBundle\Resolver\TenantResolverChain;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Wires the filter's metadata registry and fails the build on a resolver chain
 * that can never resolve anything.
 */
final class TenantFilterPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $this->assertResolversRegistered($container);
        $this->registerFilterInitializer($container);
    }

    /**
     * A chain with no resolvers silently yields "no tenant" on every request,
     * which then fails closed at the first data access. Catching it at compile
     * time turns a confusing runtime error into a configuration message.
     */
    private function assertResolversRegistered(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(TenantResolverChain::class)) {
            return;
        }

        if ([] === $container->findTaggedServiceIds(MultiTenancyTags::RESOLVER)) {
            throw new \LogicException(
                'No tenant resolvers are registered: every request would resolve to no tenant. '
                .'Enable at least one under multi_tenancy.resolvers, or tag a custom resolver with "'
                .MultiTenancyTags::RESOLVER.'".'
            );
        }
    }

    private function registerFilterInitializer(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(TenantMetadataRegistry::class)) {
            return;
        }

        $container->register(TenantFilterInitializer::class, TenantFilterInitializer::class)
            ->setArguments([new Reference(TenantMetadataRegistry::class)])
            ->addTag('kernel.event_listener', [
                'event' => 'kernel.request',
                'method' => 'onKernelRequest',
                // Ahead of the tenant listener (24) so the filter is configured
                // before any tenant is activated.
                'priority' => 32,
            ])
            ->addTag('kernel.event_listener', [
                'event' => 'console.command',
                'method' => 'onConsoleCommand',
                'priority' => 255,
            ]);
    }
}

<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\DependencyInjection\CompilerPass;

use Feroz\MultiTenancyBundle\DependencyInjection\MultiTenancyParameters;
use Feroz\MultiTenancyBundle\Doctrine\TenantEntityManagerConfigurator;
use Feroz\MultiTenancyBundle\Doctrine\TenantFilterInitializer;
use Feroz\MultiTenancyBundle\Isolation\Database\MultiDatabaseIsolationStrategy;
use Feroz\MultiTenancyBundle\Isolation\Database\TenantSwitchingMiddleware;
use Feroz\MultiTenancyBundle\Tenant\Registry\DoctrineTenantRegistry;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Attaches the tenant filter and the switching driver to the default entity
 * manager, the one TenantContext clears.
 *
 * Must run before DoctrineBundle's MiddlewaresPass, which reads the connection
 * a middleware is limited to.
 */
final class TenantDoctrinePass implements CompilerPassInterface
{
    public const int PRIORITY = 10;

    /**
     * Build parameter naming the connection that is switched per tenant.
     */
    public const string SWITCHED_CONNECTION = '.multi_tenancy.switched_connection';

    /**
     * DoctrineBundle clones a middleware for each connection it applies to.
     */
    public static function middlewareId(string $connection): string
    {
        return \sprintf('%s.%s', TenantSwitchingMiddleware::class, $connection);
    }

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('doctrine.default_entity_manager')
            || !$container->hasParameter(MultiTenancyParameters::FILTER_CLASS)
        ) {
            return;
        }

        $name = $container->getParameter('doctrine.default_entity_manager');
        \assert(\is_string($name));

        $this->enableFilter($container, $name);

        if ($container->hasDefinition(TenantSwitchingMiddleware::class)) {
            $connection = $this->connectionOf($container, $name);

            $this->assertRegistryIsNotSwitched($container, $connection);
            $this->switchConnection($container, $connection);
        }
    }

    private function enableFilter(ContainerBuilder $container, string $entityManager): void
    {
        $filterName = $container->getParameter(MultiTenancyParameters::FILTER_NAME);
        \assert(\is_string($filterName));

        $configuration = $container->getDefinition(\sprintf('doctrine.orm.%s_configuration', $entityManager));

        if (!$this->declaresFilter($configuration, $filterName)) {
            $configuration->addMethodCall('addFilter', [
                $filterName,
                $container->getParameter(MultiTenancyParameters::FILTER_CLASS),
            ]);
        }

        $container->setDefinition(
            TenantEntityManagerConfigurator::class,
            new Definition(TenantEntityManagerConfigurator::class, [
                new Reference(\sprintf('doctrine.orm.%s_manager_configurator', $entityManager)),
                new Reference(TenantFilterInitializer::class),
                $filterName,
            ]),
        );

        $container
            ->getDefinition(\sprintf('doctrine.orm.%s_entity_manager', $entityManager))
            ->setConfigurator([new Reference(TenantEntityManagerConfigurator::class), 'configure']);
    }

    /**
     * An application may declare its own filter under the same name, for
     * example to combine tenancy with another rule. That choice is kept.
     */
    private function declaresFilter(Definition $configuration, string $filterName): bool
    {
        foreach ($configuration->getMethodCalls() as $call) {
            if (\is_array($call) && 'addFilter' === $call[0] && \is_array($call[1]) && $filterName === $call[1][0]) {
                return true;
            }
        }

        return false;
    }

    /**
     * The strategy has to hold the clone made for this connection: the original
     * never sees a driver.
     */
    private function switchConnection(ContainerBuilder $container, string $connection): void
    {
        $container->setParameter(self::SWITCHED_CONNECTION, $connection);
        $container->getDefinition(TenantSwitchingMiddleware::class)
            ->clearTag('doctrine.middleware')
            ->addTag('doctrine.middleware', ['connection' => $connection]);

        $container->getDefinition(MultiDatabaseIsolationStrategy::class)
            ->replaceArgument(0, new Reference(\sprintf('doctrine.dbal.%s_connection', $connection)))
            ->replaceArgument(1, new Reference(self::middlewareId($connection)));
    }

    /**
     * The tenant list must be readable whichever tenant is active, so it cannot
     * live behind the connection that is being switched.
     */
    private function assertRegistryIsNotSwitched(ContainerBuilder $container, string $switched): void
    {
        if (!$container->hasDefinition(DoctrineTenantRegistry::class)) {
            return;
        }

        $name = $container->getParameter(MultiTenancyParameters::REGISTRY_ENTITY_MANAGER);

        if (!\is_string($name)) {
            throw new InvalidConfigurationException(
                'multi_tenancy.registry.entity_manager must be set when strategy is "database": the default '
                .'entity manager reads from whichever tenant is active, so the tenant list needs its own '
                .'entity manager on a central database.'
            );
        }

        if (!$container->hasDefinition(\sprintf('doctrine.orm.%s_entity_manager', $name))) {
            throw new InvalidConfigurationException(\sprintf(
                'multi_tenancy.registry.entity_manager "%s" is not a configured entity manager.',
                $name,
            ));
        }

        if ($this->connectionOf($container, $name) === $switched) {
            throw new InvalidConfigurationException(\sprintf(
                'multi_tenancy.registry.entity_manager "%s" uses the connection "%s", which is switched per '
                .'tenant. Give it a connection of its own.',
                $name,
                $switched,
            ));
        }
    }

    private function connectionOf(ContainerBuilder $container, string $entityManager): string
    {
        /** @var array<string, string> $connections name to service id */
        $connections = $container->getParameter('doctrine.connections');
        $reference = $container->getDefinition(\sprintf('doctrine.orm.%s_entity_manager', $entityManager))->getArgument(0);
        \assert($reference instanceof Reference);

        return (string) array_search((string) $reference, $connections, true);
    }
}

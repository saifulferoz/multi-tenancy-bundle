<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\DependencyInjection\CompilerPass;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Makes the connection and the isolation strategy use the same switching
 * middleware.
 *
 * DoctrineBundle 2.12 hands the connection a private copy of the middleware's
 * definition, so the container builds two and the strategy holds the one that
 * never sees a driver. Later versions pass a reference, and nothing changes.
 *
 * Must run after DoctrineBundle's MiddlewaresPass.
 */
final class SharedMiddlewarePass implements CompilerPassInterface
{
    public const int PRIORITY = -10;

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter(TenantDoctrinePass::SWITCHED_CONNECTION)) {
            return;
        }

        $connection = $container->getParameter(TenantDoctrinePass::SWITCHED_CONNECTION);
        \assert(\is_string($connection));

        $id = TenantDoctrinePass::middlewareId($connection);
        $middleware = $container->getDefinition($id);
        $configuration = $container->getDefinition(\sprintf('doctrine.dbal.%s_connection.configuration', $connection));

        /** @var list<array{string, list<mixed>}> $calls */
        $calls = $configuration->getMethodCalls();

        foreach ($calls as [$method, $arguments]) {
            if ('setMiddlewares' !== $method || !\is_array($arguments[0])) {
                continue;
            }

            $configuration->removeMethodCall($method)->addMethodCall($method, [array_map(
                static fn (mixed $item): mixed => $item === $middleware ? new Reference($id) : $item,
                $arguments[0],
            )]);
        }
    }
}

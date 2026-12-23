<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\DependencyInjection\CompilerPass;

use Feroz\MultiTenancyBundle\DependencyInjection\MultiTenancyParameters;
use Feroz\MultiTenancyBundle\Messenger\TenantMiddleware;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Puts TenantMiddleware first on the message buses.
 *
 * Messenger has no tag for middleware; it reads a list per bus. First matters:
 * everything after it, such as a transaction, then runs inside the tenant.
 *
 * Must run before Symfony's MessengerPass, which consumes those lists.
 */
final class TenantMessengerPass implements CompilerPassInterface
{
    public const int PRIORITY = 10;

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(TenantMiddleware::class)) {
            return;
        }

        /** @var list<string> $wanted */
        $wanted = $container->getParameter(MultiTenancyParameters::MESSENGER_BUSES);
        $buses = array_keys($container->findTaggedServiceIds('messenger.bus'));

        foreach (array_diff($wanted, $buses) as $unknown) {
            throw new InvalidConfigurationException(\sprintf(
                'multi_tenancy.messenger.buses names "%s", which is not a message bus. Configured buses: %s.',
                $unknown,
                implode(', ', $buses),
            ));
        }

        foreach ([] === $wanted ? $buses : $wanted as $bus) {
            $this->prepend($container, $bus.'.middleware');
        }
    }

    private function prepend(ContainerBuilder $container, string $parameter): void
    {
        /** @var list<array{id: string, arguments?: list<mixed>}> $middleware */
        $middleware = $container->hasParameter($parameter) ? $container->getParameter($parameter) : [];

        if (\in_array(TenantMiddleware::class, array_column($middleware, 'id'), true)) {
            return;
        }

        $container->setParameter($parameter, [['id' => TenantMiddleware::class], ...$middleware]);
    }
}

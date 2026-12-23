<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\DependencyInjection;

use Feroz\MultiTenancyBundle\Cache\TenantAwareCacheKeyGenerator;
use Feroz\MultiTenancyBundle\Cache\TenantAwareCachePoolFactory;
use Feroz\MultiTenancyBundle\Command\TenantEachCommand;
use Feroz\MultiTenancyBundle\Command\TenantListCommand;
use Feroz\MultiTenancyBundle\Command\TenantRunner;
use Feroz\MultiTenancyBundle\Command\TenantSchemaAuditCommand;
use Feroz\MultiTenancyBundle\Doctrine\Audit\TenantSchemaAuditor;
use Feroz\MultiTenancyBundle\Doctrine\EventListener\TenantWriteListener;
use Feroz\MultiTenancyBundle\Doctrine\Filter\TenantDatabaseFilter;
use Feroz\MultiTenancyBundle\Doctrine\Filter\TenantFilter;
use Feroz\MultiTenancyBundle\Doctrine\TenantFilterInitializer;
use Feroz\MultiTenancyBundle\Doctrine\TenantMetadataRegistry;
use Feroz\MultiTenancyBundle\Doctrine\UnmarkedEntityPolicy;
use Feroz\MultiTenancyBundle\EventListener\TenantRequestListener;
use Feroz\MultiTenancyBundle\Exception\InvalidTenantRegistryException;
use Feroz\MultiTenancyBundle\Isolation\Database\MultiDatabaseIsolationStrategy;
use Feroz\MultiTenancyBundle\Isolation\Database\TenantDsnResolver;
use Feroz\MultiTenancyBundle\Isolation\Database\TenantSwitchingMiddleware;
use Feroz\MultiTenancyBundle\Isolation\Discriminator\DiscriminatorIsolationStrategy;
use Feroz\MultiTenancyBundle\Isolation\NullIsolationStrategy;
use Feroz\MultiTenancyBundle\Isolation\TenantFilterActivator;
use Feroz\MultiTenancyBundle\Isolation\TenantIsolationStrategyInterface;
use Feroz\MultiTenancyBundle\Messenger\TenantMiddleware;
use Feroz\MultiTenancyBundle\Resolver\ExplicitTenantResolver;
use Feroz\MultiTenancyBundle\Resolver\HeaderTenantResolver;
use Feroz\MultiTenancyBundle\Resolver\SubdomainTenantResolver;
use Feroz\MultiTenancyBundle\Resolver\TenantResolverChain;
use Feroz\MultiTenancyBundle\Security\Api\ApiTenantAssertionListener;
use Feroz\MultiTenancyBundle\Security\Api\EntityTenantIssuerProvider;
use Feroz\MultiTenancyBundle\Security\Api\HeaderPolicy;
use Feroz\MultiTenancyBundle\Security\Api\TenantClaimExtractor;
use Feroz\MultiTenancyBundle\Security\Api\TenantClaimExtractorInterface;
use Feroz\MultiTenancyBundle\Security\Api\TenantIssuerAssertionListener;
use Feroz\MultiTenancyBundle\Security\Api\TenantIssuerExtractor;
use Feroz\MultiTenancyBundle\Security\Api\TenantIssuerProviderInterface;
use Feroz\MultiTenancyBundle\Security\TenantMembershipProviderInterface;
use Feroz\MultiTenancyBundle\Security\TenantPermissionVoter;
use Feroz\MultiTenancyBundle\Security\TenantTokenAssertionListener;
use Feroz\MultiTenancyBundle\Tenant\Registry\DoctrineTenantRegistry;
use Feroz\MultiTenancyBundle\Tenant\Registry\InMemoryTenantRegistry;
use Feroz\MultiTenancyBundle\Tenant\Registry\TenantRegistryInterface;
use Feroz\MultiTenancyBundle\Tenant\SharedOwner;
use Feroz\MultiTenancyBundle\Tenant\TenantContext;
use Feroz\MultiTenancyBundle\Tenant\TenantContextInterface;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\DependencyInjection\Extension;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class FerozMultiTenancyExtension extends Extension
{
    /**
     * Priorities are ordered so an explicit instruction beats anything inferred
     * from a request, and the (opt-in) header beats the host.
     */
    private const int PRIORITY_EXPLICIT = 300;
    private const int PRIORITY_HEADER = 200;
    private const int PRIORITY_SUBDOMAIN = 100;

    public function getAlias(): string
    {
        return Configuration::ROOT;
    }

    /**
     * @param array<array-key, mixed> $configs
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        /** @var array{
         *     preset: string|null,
         *     strategy: string,
         *     unmarked_entities: string,
         *     shared_owner: string|null,
         *     database: array{dsn_template: string|null, max_connections: int},
         *     registry: array{entity: string|null, identifier_field: string, entity_manager: string|null},
         *     resolvers: array{
         *         subdomain: array{enabled: bool, base_domain: string|null},
         *         header: array{enabled: bool, name: string},
         *         explicit: array{enabled: bool}
         *     },
         *     cache: array{enabled: bool, pools: list<string>, shared_prefix: string},
         *     messenger: array{enabled: bool, require_stamp: bool, buses: list<string>},
         *     security: array{
         *         enabled: bool,
         *         membership_provider: string|null,
         *         api: array{enabled: bool, header_policy: string, header_name: string, require_claim: bool, issuer: array{enabled: bool, provider: string|null, claim: string}}
         *     },
         *     doctrine: array{filter_name: string, write_protection: bool}
         * } $config
         */
        $config = $this->processConfiguration(new Configuration(), $configs);

        $this->registerCore($container, $config);
        $this->registerResolvers($container, $config['resolvers']);
        $this->registerIsolation($container, $config);
    }

    /**
     * @param array{
     *     preset: string|null,
     *     strategy: string,
     *     unmarked_entities: string,
     *     registry: array{entity: string|null, identifier_field: string, entity_manager: string|null},
     *     cache: array{enabled: bool, pools: list<string>, shared_prefix: string},
     *     messenger: array{enabled: bool, require_stamp: bool, buses: list<string>},
     *     security: array{
     *         enabled: bool,
     *         membership_provider: string|null,
     *         api: array{enabled: bool, header_policy: string, header_name: string, require_claim: bool, issuer: array{enabled: bool, provider: string|null, claim: string}}
     *     },
     *     doctrine: array{filter_name: string, write_protection: bool}
     * } $config
     */
    private function registerCore(ContainerBuilder $container, array $config): void
    {
        $container->setDefinition(
            TenantMetadataRegistry::class,
            new Definition(TenantMetadataRegistry::class, [
                UnmarkedEntityPolicy::from($config['unmarked_entities']),
            ]),
        );

        $this->registerTenantRegistry(
            $container,
            $config['registry'],
            UnmarkedEntityPolicy::from($config['unmarked_entities']),
        );

        $chain = new Definition(TenantResolverChain::class, [
            // Tagged services are injected in descending priority order.
            new TaggedIteratorArgument(MultiTenancyTags::RESOLVER),
            new Reference('logger', ContainerBuilder::NULL_ON_INVALID_REFERENCE),
        ]);
        $container->setDefinition(TenantResolverChain::class, $chain);

        $container->setDefinition(
            TenantContext::class,
            new Definition(TenantContext::class, [
                new Reference(TenantIsolationStrategyInterface::class),
                new Reference('doctrine.orm.entity_manager', ContainerBuilder::NULL_ON_INVALID_REFERENCE),
            ]),
        );
        $container->setAlias(TenantContextInterface::class, TenantContext::class);

        $listener = new Definition(TenantRequestListener::class, [
            new Reference(TenantResolverChain::class),
            new Reference(TenantContext::class),
        ]);
        // Priority 24: after RouterListener (32), before the firewall (8), so
        // the tenant is established before security reloads the user.
        $listener->addTag('kernel.event_listener', [
            'event' => 'kernel.request',
            'method' => 'onKernelRequest',
            'priority' => 24,
        ]);
        $listener->addTag('kernel.event_listener', [
            'event' => 'kernel.finish_request',
            'method' => 'onKernelFinishRequest',
            'priority' => 0,
        ]);
        $container->setDefinition(TenantRequestListener::class, $listener);

        $tenantsShareTables = 'database' !== $config['strategy'];

        $this->registerCommands($container, $tenantsShareTables);
        $this->registerCache($container, $config['cache']);
        $this->registerMessenger($container, $config['messenger']);
        $this->registerSecurity($container, $config['security'], Preset::Api->value === $config['preset']);

        if ($config['doctrine']['write_protection']) {
            $writeListener = new Definition(TenantWriteListener::class, [
                new Reference(TenantContextInterface::class),
                new Reference(TenantMetadataRegistry::class),
                new Reference('logger', ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                $tenantsShareTables,
            ]);
            $writeListener->addTag('doctrine.event_listener', ['event' => 'onFlush']);
            $container->setDefinition(TenantWriteListener::class, $writeListener);
        }
    }

    /**
     * @param array{
     *     enabled: bool,
     *     membership_provider: string|null,
     *     api: array{enabled: bool, header_policy: string, header_name: string, require_claim: bool, issuer: array{enabled: bool, provider: string|null, claim: string}}
     * } $security
     */
    private function registerSecurity(
        ContainerBuilder $container,
        array $security,
        bool $presetEnabledSecurity = false,
    ): void {
        if (!$security['enabled']) {
            return;
        }

        OptionalPackage::require('multi_tenancy.security.enabled', 'symfony/security-bundle', TokenStorageInterface::class);

        $providerId = $security['membership_provider'];

        if (null === $providerId) {
            throw new InvalidConfigurationException(\sprintf(
                'multi_tenancy.security.membership_provider must name a service implementing %s. '
                .'Authorization derives from the membership, so there is no safe default.%s',
                TenantMembershipProviderInterface::class,
                // Security is on implicitly under this preset, so say so - the
                // application never wrote security.enabled itself.
                $presetEnabledSecurity
                    ? ' Security is enabled by preset: api; set security.enabled: false to turn it off.'
                    : '',
            ));
        }

        $container->setAlias(TenantMembershipProviderInterface::class, $providerId);

        $voter = new Definition(TenantPermissionVoter::class, [
            new Reference(TenantContextInterface::class),
            new Reference(TenantMembershipProviderInterface::class),
            new Reference('logger', ContainerBuilder::NULL_ON_INVALID_REFERENCE),
        ]);
        $voter->addTag('security.voter');
        $container->setDefinition(TenantPermissionVoter::class, $voter);

        // Priority 4: after the firewall (8) authenticates, before the
        // controller. The first point where both tenant and token exist.
        $assertion = new Definition(TenantTokenAssertionListener::class, [
            new Reference('security.token_storage'),
            new Reference(TenantContextInterface::class),
            new Reference('request_stack'),
            new Reference('logger', ContainerBuilder::NULL_ON_INVALID_REFERENCE),
        ]);
        $assertion->addTag('kernel.event_listener', [
            'event' => 'kernel.request',
            'method' => 'onKernelRequest',
            'priority' => 4,
        ]);
        $container->setDefinition(TenantTokenAssertionListener::class, $assertion);

        if ($security['api']['enabled']) {
            $this->registerApiSecurity($container, $security['api']);
        }
    }

    /**
     * @param array{
     *     enabled: bool,
     *     header_policy: string,
     *     header_name: string,
     *     require_claim: bool,
     *     issuer: array{enabled: bool, provider: string|null, claim: string}
     * } $api
     */
    private function registerApiSecurity(ContainerBuilder $container, array $api): void
    {
        $container->setDefinition(
            TenantClaimExtractor::class,
            new Definition(TenantClaimExtractor::class),
        );
        $container->setAlias(TenantClaimExtractorInterface::class, TenantClaimExtractor::class);

        $listener = new Definition(ApiTenantAssertionListener::class, [
            new Reference('security.token_storage'),
            new Reference(TenantContextInterface::class),
            new Reference(TenantClaimExtractorInterface::class),
            HeaderPolicy::from($api['header_policy']),
            $api['header_name'],
            $api['require_claim'],
            new Reference('logger', ContainerBuilder::NULL_ON_INVALID_REFERENCE),
        ]);
        $listener->addTag('kernel.event_listener', [
            'event' => 'kernel.request',
            'method' => 'onKernelRequest',
            'priority' => 4,
        ]);
        $container->setDefinition(ApiTenantAssertionListener::class, $listener);

        if ($api['issuer']['enabled']) {
            $this->registerIssuerValidation($container, $api['issuer']);
        }
    }

    /**
     * @param array{enabled: bool, provider: string|null, claim: string} $issuer
     */
    private function registerIssuerValidation(ContainerBuilder $container, array $issuer): void
    {
        $container->setDefinition(
            TenantIssuerExtractor::class,
            new Definition(TenantIssuerExtractor::class, [$issuer['claim']]),
        );

        if (null === $issuer['provider']) {
            $container->setDefinition(
                EntityTenantIssuerProvider::class,
                new Definition(EntityTenantIssuerProvider::class),
            );
            $container->setAlias(TenantIssuerProviderInterface::class, EntityTenantIssuerProvider::class);
        } else {
            $container->setAlias(TenantIssuerProviderInterface::class, $issuer['provider']);
        }

        $definition = new Definition(TenantIssuerAssertionListener::class, [
            new Reference('security.token_storage'),
            new Reference(TenantContextInterface::class),
            new Reference(TenantIssuerExtractor::class),
            new Reference(TenantIssuerProviderInterface::class),
            new Reference('logger', ContainerBuilder::NULL_ON_INVALID_REFERENCE),
        ]);
        // Priority 5: after the firewall (8), and ahead of the claim assertion
        // (4), so a token from the wrong provider is rejected before its claims
        // are trusted for anything.
        $definition->addTag('kernel.event_listener', [
            'event' => 'kernel.request',
            'method' => 'onKernelRequest',
            'priority' => 5,
        ]);
        $container->setDefinition(TenantIssuerAssertionListener::class, $definition);
    }

    /**
     * @param array{enabled: bool, pools: list<string>, shared_prefix: string} $cache
     */
    private function registerCache(ContainerBuilder $container, array $cache): void
    {
        if (!$cache['enabled']) {
            return;
        }

        OptionalPackage::require('multi_tenancy.cache.enabled', 'symfony/cache', AdapterInterface::class);

        if ([] === $cache['pools']) {
            throw new InvalidConfigurationException(
                'multi_tenancy.cache.pools must name at least one pool. Decorating every pool would '
                .'namespace Symfony\'s own system caches per tenant, which breaks boot-time entries '
                .'cached before any tenant is resolved.'
            );
        }

        $container->setDefinition(
            TenantAwareCacheKeyGenerator::class,
            new Definition(TenantAwareCacheKeyGenerator::class, [
                new Reference(TenantContextInterface::class),
                $cache['shared_prefix'],
            ]),
        );

        foreach ($cache['pools'] as $poolId) {
            $decorator = new Definition(CacheItemPoolInterface::class, [
                new Reference('.inner'),
                new Reference(TenantAwareCacheKeyGenerator::class),
            ]);
            $decorator->setFactory([TenantAwareCachePoolFactory::class, 'decorate']);
            $decorator->setDecoratedService($poolId);
            $container->setDefinition($poolId.'.tenant_aware', $decorator);
        }
    }

    /**
     * @param array{enabled: bool, require_stamp: bool, buses: list<string>} $messenger
     */
    private function registerMessenger(ContainerBuilder $container, array $messenger): void
    {
        if (!$messenger['enabled']) {
            return;
        }

        OptionalPackage::require('multi_tenancy.messenger.enabled', 'symfony/messenger', MiddlewareInterface::class);

        $middleware = new Definition(TenantMiddleware::class, [
            new Reference(TenantContextInterface::class),
            new Reference(TenantRegistryInterface::class),
            $messenger['require_stamp'],
            new Reference('logger', ContainerBuilder::NULL_ON_INVALID_REFERENCE),
        ]);
        $container->setDefinition(TenantMiddleware::class, $middleware);
        $container->setParameter(MultiTenancyParameters::MESSENGER_BUSES, $messenger['buses']);
    }

    private function registerCommands(ContainerBuilder $container, bool $tenantsShareTables): void
    {
        $runner = new Definition(TenantRunner::class, [
            new Reference(TenantContextInterface::class),
            new Reference('logger', ContainerBuilder::NULL_ON_INVALID_REFERENCE),
        ]);
        $container->setDefinition(TenantRunner::class, $runner);

        $list = new Definition(TenantListCommand::class, [new Reference(TenantRegistryInterface::class)]);
        $list->addTag('console.command');
        $container->setDefinition(TenantListCommand::class, $list);

        $each = new Definition(TenantEachCommand::class, [
            new Reference(TenantRegistryInterface::class),
            new Reference(TenantRunner::class),
        ]);
        $each->addTag('console.command');
        $container->setDefinition(TenantEachCommand::class, $each);

        $container->setDefinition(
            TenantSchemaAuditor::class,
            new Definition(TenantSchemaAuditor::class, [
                new Reference('doctrine.orm.entity_manager'),
                new Reference(TenantMetadataRegistry::class),
                $tenantsShareTables,
            ]),
        );

        $audit = new Definition(TenantSchemaAuditCommand::class, [
            new Reference(TenantSchemaAuditor::class),
        ]);
        $audit->addTag('console.command');
        $container->setDefinition(TenantSchemaAuditCommand::class, $audit);
    }

    /**
     * @param array{entity: string|null, identifier_field: string, entity_manager: string|null} $registry
     */
    private function registerTenantRegistry(
        ContainerBuilder $container,
        array $registry,
        UnmarkedEntityPolicy $policy,
    ): void {
        if (null === $registry['entity']) {
            // Empty in-memory registry so the bundle boots out of the box.
            // Nothing resolves until an entity is configured or this alias is
            // overridden, which fails closed rather than open.
            $container->setDefinition(
                InMemoryTenantRegistry::class,
                new Definition(InMemoryTenantRegistry::class, [[]]),
            );
            $container->setAlias(TenantRegistryInterface::class, InMemoryTenantRegistry::class);

            return;
        }

        $entity = $registry['entity'];

        // Fail at build time rather than on the first request that resolves.
        if (!class_exists($entity)) {
            throw new InvalidConfigurationException(\sprintf(
                'multi_tenancy.registry.entity "%s" does not exist.',
                $entity,
            ));
        }

        if (!is_a($entity, TenantInterface::class, allow_string: true)) {
            throw new InvalidConfigurationException(\sprintf(
                'multi_tenancy.registry.entity "%s" must implement %s.',
                $entity,
                TenantInterface::class,
            ));
        }

        // Looked up before a tenant is known, so the filter would refuse it.
        if ((new TenantMetadataRegistry($policy))->for($entity)->isAware()) {
            throw InvalidTenantRegistryException::notTenantShared($entity);
        }

        $definition = new Definition(DoctrineTenantRegistry::class, [
            new Reference(null === $registry['entity_manager']
                ? 'doctrine.orm.entity_manager'
                : \sprintf('doctrine.orm.%s_entity_manager', $registry['entity_manager'])),
            $entity,
            $registry['identifier_field'],
        ]);
        // Workers live for hours. Without a reset a suspended tenant would be
        // served from the memo until the process restarts.
        $definition->addTag('kernel.reset', ['method' => 'reset']);
        $container->setDefinition(DoctrineTenantRegistry::class, $definition);
        $container->setParameter(MultiTenancyParameters::REGISTRY_ENTITY_MANAGER, $registry['entity_manager']);
        $container->setAlias(TenantRegistryInterface::class, DoctrineTenantRegistry::class);
    }

    /**
     * @param array{
     *     subdomain: array{enabled: bool, base_domain: string|null},
     *     header: array{enabled: bool, name: string},
     *     explicit: array{enabled: bool}
     * } $resolvers
     */
    private function registerResolvers(ContainerBuilder $container, array $resolvers): void
    {
        if ($resolvers['explicit']['enabled']) {
            $definition = new Definition(ExplicitTenantResolver::class, [
                new Reference(TenantRegistryInterface::class),
            ]);
            $definition->addTag(MultiTenancyTags::RESOLVER, ['priority' => self::PRIORITY_EXPLICIT]);
            $container->setDefinition(ExplicitTenantResolver::class, $definition);
        }

        if ($resolvers['header']['enabled']) {
            $definition = new Definition(HeaderTenantResolver::class, [
                new Reference(TenantRegistryInterface::class),
                $resolvers['header']['name'],
            ]);
            $definition->addTag(MultiTenancyTags::RESOLVER, ['priority' => self::PRIORITY_HEADER]);
            $container->setDefinition(HeaderTenantResolver::class, $definition);
        }

        if ($resolvers['subdomain']['enabled']) {
            $baseDomain = $resolvers['subdomain']['base_domain'];

            if (null === $baseDomain || '' === $baseDomain) {
                throw new InvalidConfigurationException(
                    'multi_tenancy.resolvers.subdomain.base_domain must be set when the subdomain '
                    .'resolver is enabled: the tenant label is found by stripping this suffix, and '
                    .'guessing it by counting dots breaks on multi-label suffixes such as co.uk.'
                );
            }

            $definition = new Definition(SubdomainTenantResolver::class, [
                new Reference(TenantRegistryInterface::class),
                $baseDomain,
            ]);
            $definition->addTag(MultiTenancyTags::RESOLVER, ['priority' => self::PRIORITY_SUBDOMAIN]);
            $container->setDefinition(SubdomainTenantResolver::class, $definition);
        }
    }

    /**
     * @param array{
     *     strategy: string,
     *     shared_owner: string|null,
     *     database: array{dsn_template: string|null, max_connections: int},
     *     doctrine: array{filter_name: string}
     * } $config
     */
    private function registerIsolation(ContainerBuilder $container, array $config): void
    {
        $sharedOwner = $config['shared_owner'];

        if ('discriminator' !== $config['strategy'] && null !== $sharedOwner && '' !== $sharedOwner) {
            throw new InvalidConfigurationException(\sprintf(
                'multi_tenancy.shared_owner requires strategy "discriminator"; got "%s". Tenants can '
                .'read shared rows only where they share a table.',
                $config['strategy'],
            ));
        }

        if ('database' === $config['strategy']) {
            $this->registerDatabaseStrategy($container, $config['database']);
            $this->registerFilter($container, TenantDatabaseFilter::class, $config['doctrine']['filter_name']);

            return;
        }

        if ('discriminator' === $config['strategy']) {
            $container->setDefinition(
                SharedOwner::class,
                new Definition(SharedOwner::class, [new Reference(TenantRegistryInterface::class), $sharedOwner]),
            );
            $container->setDefinition(
                DiscriminatorIsolationStrategy::class,
                new Definition(DiscriminatorIsolationStrategy::class, [
                    new Reference('doctrine.orm.entity_manager'),
                    $config['doctrine']['filter_name'],
                    TenantFilter::PARAMETER,
                    new Reference(TenantFilterInitializer::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                    new Reference(SharedOwner::class),
                ]),
            );
            $container->setAlias(TenantIsolationStrategyInterface::class, DiscriminatorIsolationStrategy::class);
            $this->registerFilter($container, TenantFilter::class, $config['doctrine']['filter_name']);

            return;
        }

        $container->setDefinition(NullIsolationStrategy::class, new Definition(NullIsolationStrategy::class));
        $container->setAlias(TenantIsolationStrategyInterface::class, NullIsolationStrategy::class);
    }

    /**
     * Read by TenantDoctrinePass, which can see DoctrineBundle's services.
     *
     * @param class-string $filterClass
     */
    private function registerFilter(ContainerBuilder $container, string $filterClass, string $filterName): void
    {
        $container->setParameter(MultiTenancyParameters::FILTER_CLASS, $filterClass);
        $container->setParameter(MultiTenancyParameters::FILTER_NAME, $filterName);

        $container->setDefinition(
            TenantFilterActivator::class,
            new Definition(TenantFilterActivator::class, [
                new Reference('doctrine.orm.entity_manager'),
                $filterName,
                TenantFilter::PARAMETER,
                new Reference(TenantFilterInitializer::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
            ]),
        );
    }

    /**
     * @param array{dsn_template: string|null, max_connections: int} $database
     */
    private function registerDatabaseStrategy(ContainerBuilder $container, array $database): void
    {
        $template = $database['dsn_template'];

        if (null === $template || '' === $template) {
            throw new InvalidConfigurationException(
                'multi_tenancy.database.dsn_template must be set when strategy is "database".'
            );
        }

        if (!str_contains($template, TenantDsnResolver::PLACEHOLDER)) {
            throw new InvalidConfigurationException(\sprintf(
                'multi_tenancy.database.dsn_template must contain the placeholder "%s", or every '
                .'tenant would resolve to the same database.',
                TenantDsnResolver::PLACEHOLDER,
            ));
        }

        $container->setDefinition(
            TenantDsnResolver::class,
            new Definition(TenantDsnResolver::class, [$template]),
        );

        // DoctrineBundle builds the driver from a class name, not a service, so
        // it cannot be decorated through DI. Middleware is the supported seam.
        $middleware = new Definition(TenantSwitchingMiddleware::class, [
            new Reference(TenantDsnResolver::class),
            $database['max_connections'],
        ]);
        // TenantDoctrinePass restricts it to the connection being switched and
        // points the strategy at the instance DoctrineBundle creates for it.
        $middleware->addTag('doctrine.middleware');
        $container->setDefinition(TenantSwitchingMiddleware::class, $middleware);

        $container->setDefinition(
            MultiDatabaseIsolationStrategy::class,
            new Definition(MultiDatabaseIsolationStrategy::class, [
                new Reference('database_connection'),
                new Reference(TenantSwitchingMiddleware::class),
                new Reference(TenantFilterActivator::class),
            ]),
        );
        $container->setAlias(TenantIsolationStrategyInterface::class, MultiDatabaseIsolationStrategy::class);
    }
}

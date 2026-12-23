<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\DependencyInjection;

use Feroz\MultiTenancyBundle\Doctrine\UnmarkedEntityPolicy;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

final class Configuration implements ConfigurationInterface
{
    public const string ROOT = 'multi_tenancy';

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder(self::ROOT);

        $treeBuilder->getRootNode()
            // Applied before validation so anything the application states
            // explicitly still wins - a preset that overrode real config would
            // be worse than no preset at all.
            ->beforeNormalization()
                ->always(static function (mixed $config): mixed {
                    return \is_array($config) ? Preset::apply($config) : $config;
                })
            ->end()
            ->children()
                ->enumNode('preset')
                    ->values(array_map(static fn (Preset $p): string => $p->value, Preset::cases()))
                    ->defaultNull()
                    ->info(
                        'Starting point for a common deployment shape. Every key it sets can be '
                        .'overridden by stating it explicitly; see Preset for what each one does.'
                    )
                ->end()
                ->enumNode('strategy')
                    ->values(['discriminator', 'database', 'none'])
                    ->defaultValue('discriminator')
                    ->info('Isolation strategy. Schema-per-tenant arrives in a later phase.')
                ->end()
                ->arrayNode('database')
                    ->addDefaultsIfNotSet()
                    ->info('Settings for strategy: database.')
                    ->children()
                        ->scalarNode('dsn_template')
                            ->defaultNull()
                            ->info(
                                'e.g. mysql://user:pass@host/tenant_%identifier%. Required when '
                                .'strategy is "database".'
                            )
                        ->end()
                        ->integerNode('max_connections')
                            ->min(1)
                            ->defaultValue(5)
                            ->info(
                                'Bounds the per-tenant connection pool so a worker iterating many '
                                .'tenants cannot exhaust the server max_connections.'
                            )
                        ->end()
                    ->end()
                ->end()
                ->enumNode('unmarked_entities')
                    ->values(array_map(
                        static fn (UnmarkedEntityPolicy $p): string => $p->value,
                        UnmarkedEntityPolicy::cases(),
                    ))
                    ->defaultValue(UnmarkedEntityPolicy::Strict->value)
                    ->info('strict: an entity with neither #[TenantAware] nor #[TenantShared] is a configuration error.')
                ->end()
                ->scalarNode('shared_owner')
                    ->defaultNull()
                    ->info(
                        'Identifier of the tenant whose rows every tenant may read, on entities marked '
                        .'#[TenantAware(readShared: true)]. Only that tenant can write them. Requires '
                        .'strategy "discriminator". Empty means nothing is shared.'
                    )
                ->end()
                ->arrayNode('registry')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('entity')
                            ->defaultNull()
                            ->info(
                                'Doctrine entity implementing TenantInterface. It must be #[TenantShared]: '
                                .'it is looked up before a tenant is known. Defaults to an empty in-memory '
                                .'registry when unset.'
                            )
                        ->end()
                        ->scalarNode('identifier_field')->defaultValue('identifier')->end()
                        ->scalarNode('entity_manager')
                            ->defaultNull()
                            ->info(
                                'Name of the entity manager that holds the tenant list. Defaults to the '
                                .'default one. Required with strategy "database", where the default one '
                                .'reads from whichever tenant is active.'
                            )
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('resolvers')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('subdomain')
                            ->canBeDisabled()
                            ->children()
                                ->scalarNode('base_domain')
                                    ->defaultNull()
                                    ->info('e.g. app.example.com. Required when this resolver is enabled.')
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('header')
                            // Disabled by default: a client-supplied header naming
                            // the tenant is a one-header privilege escalation
                            // unless stripped at the edge proxy.
                            ->canBeEnabled()
                            ->children()
                                ->scalarNode('name')->defaultValue('X-Tenant-Id')->end()
                            ->end()
                        ->end()
                        ->arrayNode('explicit')
                            ->canBeDisabled()
                            ->info('Resolves --tenant on the console and explicit test/Messenger contexts.')
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('cache')
                    ->addDefaultsIfNotSet()
                    ->info('Requires symfony/cache.')
                    ->children()
                        ->booleanNode('enabled')
                            ->defaultFalse()
                            ->info('Namespaces cache keys by the active tenant.')
                        ->end()
                        ->arrayNode('pools')
                            ->scalarPrototype()->end()
                            ->info(
                                'Service ids of cache pools to make tenant-aware. Named explicitly '
                                .'rather than applied to every pool: Symfony\'s system caches (router, '
                                .'validator, container metadata) are global by design and decorating '
                                .'them would namespace boot-time entries per tenant.'
                            )
                        ->end()
                        ->scalarNode('shared_prefix')
                            ->defaultValue('shared')
                            ->info('Namespace used for entries cached with no tenant active.')
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('messenger')
                    ->addDefaultsIfNotSet()
                    ->info('Requires symfony/messenger.')
                    ->children()
                        ->booleanNode('enabled')
                            ->defaultFalse()
                            ->info('Stamps the tenant on dispatch and re-establishes it on consumption.')
                        ->end()
                        ->booleanNode('require_stamp')
                            ->defaultTrue()
                            ->info(
                                'Refuse messages that arrive with no tenant stamp. Disabling this lets '
                                .'handlers run with no tenant, which fails closed at the first data access.'
                            )
                        ->end()
                        ->arrayNode('buses')
                            ->scalarPrototype()->end()
                            ->info(
                                'Ids of the message buses that carry a tenant. Empty means all of them. Leave '
                                .'out a bus that receives messages from systems that know nothing of tenants.'
                            )
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('security')
                    ->addDefaultsIfNotSet()
                    ->info('Requires symfony/security-bundle.')
                    ->children()
                        ->booleanNode('enabled')
                            ->defaultFalse()
                            ->info('Registers the tenant membership provider, voter and token assertions.')
                        ->end()
                        ->scalarNode('membership_provider')
                            ->defaultNull()
                            ->info('Service id implementing TenantMembershipProviderInterface. Required when enabled.')
                        ->end()
                        ->arrayNode('api')
                            ->addDefaultsIfNotSet()
                            ->info('Stateless (token-authenticated) requests.')
                            ->children()
                                ->booleanNode('enabled')->defaultFalse()->end()
                                ->enumNode('header_policy')
                                    ->values(['require_match', 'reject', 'ignore'])
                                    ->defaultValue('require_match')
                                    ->info('What to do with a client-supplied tenant header that disagrees with the token claim.')
                                ->end()
                                ->scalarNode('header_name')->defaultValue('X-Tenant-Id')->end()
                                ->booleanNode('require_claim')
                                    ->defaultTrue()
                                    ->info('Reject tokens carrying no tenant claim. A token with no tenant is not valid everywhere.')
                                ->end()
                                ->arrayNode('issuer')
                                    ->addDefaultsIfNotSet()
                                    ->info(
                                        'Validates the token issuer against the tenant. Essential with one identity '
                                        .'provider realm per tenant: any trusted realm can mint a token carrying any '
                                        .'tenant claim, so only the issuer binds a token to a tenant.'
                                    )
                                    ->children()
                                        ->booleanNode('enabled')->defaultFalse()->end()
                                        ->scalarNode('provider')
                                            ->defaultNull()
                                            ->info(
                                                'Service id implementing TenantIssuerProviderInterface. Defaults to '
                                                .'reading the issuer off tenant entities implementing TenantIssuerAware.'
                                            )
                                        ->end()
                                        ->scalarNode('claim')->defaultValue('iss')->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('doctrine')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('filter_name')->defaultValue('tenant')->end()
                        ->booleanNode('write_protection')
                            ->defaultTrue()
                            ->info('Rejects inserts, updates and deletions that cross tenants. Disable at your peril.')
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;

        return $treeBuilder;
    }
}

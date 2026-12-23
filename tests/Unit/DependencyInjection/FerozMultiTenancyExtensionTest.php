<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Unit\DependencyInjection;

use Feroz\MultiTenancyBundle\Cache\TenantAwareCacheKeyGenerator;
use Feroz\MultiTenancyBundle\Cache\TenantAwareCachePoolFactory;
use Feroz\MultiTenancyBundle\Command\TenantSchemaAuditCommand;
use Feroz\MultiTenancyBundle\DependencyInjection\CompilerPass\SharedMiddlewarePass;
use Feroz\MultiTenancyBundle\DependencyInjection\CompilerPass\TenantDoctrinePass;
use Feroz\MultiTenancyBundle\DependencyInjection\CompilerPass\TenantFilterPass;
use Feroz\MultiTenancyBundle\DependencyInjection\CompilerPass\TenantMessengerPass;
use Feroz\MultiTenancyBundle\DependencyInjection\FerozMultiTenancyExtension;
use Feroz\MultiTenancyBundle\DependencyInjection\MultiTenancyTags;
use Feroz\MultiTenancyBundle\DependencyInjection\OptionalPackage;
use Feroz\MultiTenancyBundle\Doctrine\Audit\TenantSchemaAuditor;
use Feroz\MultiTenancyBundle\Doctrine\EventListener\TenantWriteListener;
use Feroz\MultiTenancyBundle\Doctrine\TenantMetadataRegistry;
use Feroz\MultiTenancyBundle\Exception\InvalidTenantRegistryException;
use Feroz\MultiTenancyBundle\Isolation\Database\MultiDatabaseIsolationStrategy;
use Feroz\MultiTenancyBundle\Isolation\Database\TenantSwitchingMiddleware;
use Feroz\MultiTenancyBundle\Isolation\Discriminator\DiscriminatorIsolationStrategy;
use Feroz\MultiTenancyBundle\Isolation\NullIsolationStrategy;
use Feroz\MultiTenancyBundle\Isolation\TenantIsolationStrategyInterface;
use Feroz\MultiTenancyBundle\Messenger\TenantMiddleware;
use Feroz\MultiTenancyBundle\Resolver\ExplicitTenantResolver;
use Feroz\MultiTenancyBundle\Resolver\HeaderTenantResolver;
use Feroz\MultiTenancyBundle\Resolver\SubdomainTenantResolver;
use Feroz\MultiTenancyBundle\Security\Api\ApiTenantAssertionListener;
use Feroz\MultiTenancyBundle\Security\Api\EntityTenantIssuerProvider;
use Feroz\MultiTenancyBundle\Security\Api\HeaderPolicy;
use Feroz\MultiTenancyBundle\Security\Api\TenantIssuerAssertionListener;
use Feroz\MultiTenancyBundle\Security\Api\TenantIssuerProviderInterface;
use Feroz\MultiTenancyBundle\Security\TenantPermissionVoter;
use Feroz\MultiTenancyBundle\Security\TenantTokenAssertionListener;
use Feroz\MultiTenancyBundle\Tenant\Registry\DoctrineTenantRegistry;
use Feroz\MultiTenancyBundle\Tenant\Registry\InMemoryTenantRegistry;
use Feroz\MultiTenancyBundle\Tenant\Registry\TenantRegistryInterface;
use Feroz\MultiTenancyBundle\Tenant\TenantContextInterface;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\TenantEntity;
use Feroz\MultiTenancyBundle\Tests\Unit\DependencyInjection\Fixtures\TenantAwareTenant;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

#[CoversClass(InvalidTenantRegistryException::class)]
#[CoversClass(TenantMessengerPass::class)]
#[CoversClass(SharedMiddlewarePass::class)]
#[CoversClass(TenantDoctrinePass::class)]
#[CoversClass(OptionalPackage::class)]
#[CoversClass(TenantAwareCacheKeyGenerator::class)]
#[CoversClass(TenantAwareCachePoolFactory::class)]
#[CoversClass(TenantSchemaAuditCommand::class)]
#[CoversClass(MultiTenancyTags::class)]
#[CoversClass(TenantSchemaAuditor::class)]
#[CoversClass(TenantWriteListener::class)]
#[CoversClass(TenantMetadataRegistry::class)]
#[CoversClass(MultiDatabaseIsolationStrategy::class)]
#[CoversClass(TenantSwitchingMiddleware::class)]
#[CoversClass(DiscriminatorIsolationStrategy::class)]
#[CoversClass(NullIsolationStrategy::class)]
#[CoversClass(TenantMiddleware::class)]
#[CoversClass(ExplicitTenantResolver::class)]
#[CoversClass(HeaderTenantResolver::class)]
#[CoversClass(SubdomainTenantResolver::class)]
#[CoversClass(ApiTenantAssertionListener::class)]
#[CoversClass(EntityTenantIssuerProvider::class)]
#[CoversClass(TenantIssuerAssertionListener::class)]
#[CoversClass(TenantPermissionVoter::class)]
#[CoversClass(TenantTokenAssertionListener::class)]
#[CoversClass(DoctrineTenantRegistry::class)]
#[CoversClass(InMemoryTenantRegistry::class)]
#[CoversClass(FerozMultiTenancyExtension::class)]
#[CoversClass(TenantFilterPass::class)]
final class FerozMultiTenancyExtensionTest extends TestCase
{
    /**
     * @param array<array-key, mixed> $config
     */
    private function build(array $config = [], bool $compile = false): ContainerBuilder
    {
        $container = new ContainerBuilder();
        // Stand in for DoctrineBundle, which is not booted in a unit test.
        $container->setDefinition('doctrine.orm.entity_manager', new Definition(\stdClass::class));

        (new FerozMultiTenancyExtension())->load([$config], $container);

        if ($compile) {
            $container->addCompilerPass(new TenantFilterPass());
            $container->compile();
        }

        return $container;
    }

    public function testRegistersCoreServicesWithDefaults(): void
    {
        $container = $this->build(['resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']]]);

        self::assertTrue($container->hasDefinition(TenantMetadataRegistry::class));
        self::assertTrue($container->hasAlias(TenantContextInterface::class));
        self::assertTrue($container->hasAlias(TenantIsolationStrategyInterface::class));
    }

    public function testDiscriminatorIsTheDefaultStrategy(): void
    {
        $container = $this->build(['resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']]]);

        self::assertSame(
            DiscriminatorIsolationStrategy::class,
            (string) $container->getAlias(TenantIsolationStrategyInterface::class),
        );
    }

    public function testStrategyCanBeDisabled(): void
    {
        $container = $this->build([
            'strategy' => 'none',
            'resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']],
        ]);

        self::assertSame(
            NullIsolationStrategy::class,
            (string) $container->getAlias(TenantIsolationStrategyInterface::class),
        );
    }

    /**
     * The header resolver is a one-header privilege escalation unless stripped
     * at the edge, so it must never be on unless asked for.
     */
    public function testHeaderResolverIsDisabledByDefault(): void
    {
        $container = $this->build(['resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']]]);

        self::assertFalse($container->hasDefinition(HeaderTenantResolver::class));
    }

    public function testHeaderResolverCanBeEnabled(): void
    {
        $container = $this->build([
            'resolvers' => [
                'subdomain' => ['base_domain' => 'app.example.com'],
                'header' => ['enabled' => true, 'name' => 'X-Acme-Tenant'],
            ],
        ]);

        self::assertTrue($container->hasDefinition(HeaderTenantResolver::class));
        self::assertSame(
            'X-Acme-Tenant',
            $container->getDefinition(HeaderTenantResolver::class)->getArgument(1),
        );
    }

    /**
     * Guessing the tenant label by counting dots breaks on multi-label public
     * suffixes, so the suffix must be configured explicitly.
     */
    public function testSubdomainResolverRequiresABaseDomain(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->build();
    }

    public function testSubdomainResolverCanBeDisabledEntirely(): void
    {
        $container = $this->build(['resolvers' => ['subdomain' => ['enabled' => false]]]);

        self::assertFalse($container->hasDefinition(SubdomainTenantResolver::class));
        self::assertTrue($container->hasDefinition(ExplicitTenantResolver::class));
    }

    public function testResolverPrioritiesPlaceExplicitAboveSubdomain(): void
    {
        $container = $this->build([
            'resolvers' => [
                'subdomain' => ['base_domain' => 'app.example.com'],
                'header' => ['enabled' => true],
            ],
        ]);

        $priority = static fn (string $id): int => self::priority($container, $id, MultiTenancyTags::RESOLVER);

        self::assertGreaterThan($priority(HeaderTenantResolver::class), $priority(ExplicitTenantResolver::class));
        self::assertGreaterThan($priority(SubdomainTenantResolver::class), $priority(HeaderTenantResolver::class));
    }

    public function testWriteProtectionIsRegisteredByDefault(): void
    {
        $container = $this->build(['resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']]]);

        self::assertTrue($container->hasDefinition(TenantWriteListener::class));
    }

    public function testWriteProtectionCanBeDisabled(): void
    {
        $container = $this->build([
            'resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']],
            'doctrine' => ['write_protection' => false],
        ]);

        self::assertFalse($container->hasDefinition(TenantWriteListener::class));
    }

    /**
     * A chain with no resolvers resolves nothing on every request. Better to
     * fail the build than to fail closed confusingly at runtime.
     */
    public function testCompilationFailsWhenNoResolversAreRegistered(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('No tenant resolvers are registered');

        $this->build([
            'resolvers' => [
                'subdomain' => ['enabled' => false],
                'explicit' => ['enabled' => false],
            ],
        ], compile: true);
    }

    public function testDefaultsToTheInMemoryRegistry(): void
    {
        $container = $this->build(['resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']]]);

        self::assertSame(
            InMemoryTenantRegistry::class,
            (string) $container->getAlias(TenantRegistryInterface::class),
        );
    }

    public function testDoctrineRegistryIsUsedWhenAnEntityIsConfigured(): void
    {
        $container = $this->build([
            'resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']],
            'registry' => ['entity' => TenantEntity::class],
        ]);

        self::assertSame(
            DoctrineTenantRegistry::class,
            (string) $container->getAlias(TenantRegistryInterface::class),
        );
        self::assertSame(
            TenantEntity::class,
            $container->getDefinition(DoctrineTenantRegistry::class)->getArgument(1),
        );
    }

    /**
     * A typo in the entity class must fail the build, not the first request
     * that happens to resolve a tenant.
     */
    public function testUnknownRegistryEntityIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('does not exist');

        $this->build([
            'resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']],
            'registry' => ['entity' => 'App\\Entity\\Nope'],
        ]);
    }

    public function testRegistryEntityMustImplementTenantInterface(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('must implement');

        $this->build([
            'resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']],
            'registry' => ['entity' => \stdClass::class],
        ]);
    }

    public function testDatabaseStrategyRegistersTheSwitchingMiddleware(): void
    {
        $container = $this->build([
            'strategy' => 'database',
            'database' => ['dsn_template' => 'mysql://u:p@db/tenant_%identifier%'],
            'resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']],
        ]);

        self::assertSame(
            MultiDatabaseIsolationStrategy::class,
            (string) $container->getAlias(TenantIsolationStrategyInterface::class),
        );
        self::assertTrue(
            $container->getDefinition(TenantSwitchingMiddleware::class)->hasTag('doctrine.middleware'),
            'the driver can only be wrapped through DBAL middleware',
        );
    }

    public function testDatabaseStrategyRequiresADsnTemplate(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('dsn_template must be set');

        $this->build([
            'strategy' => 'database',
            'resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']],
        ]);
    }

    /**
     * A template without the placeholder points every tenant at one database,
     * which is silent cross-tenant access rather than an obvious failure.
     */
    #[DataProvider('strategiesWithoutASharedTable')]
    public function testASharedOwnerNeedsTenantsToShareTables(string $strategy): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('shared_owner requires strategy "discriminator"; got "'.$strategy.'"');

        $this->build([
            'strategy' => $strategy,
            'shared_owner' => 'platform',
            'resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']],
        ]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function strategiesWithoutASharedTable(): iterable
    {
        yield 'database' => ['database'];
        yield 'none' => ['none'];
    }

    public function testDsnTemplateMustContainThePlaceholder(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('placeholder');

        $this->build([
            'strategy' => 'database',
            'database' => ['dsn_template' => 'mysql://u:p@db/single_database'],
            'resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']],
        ]);
    }

    /**
     * Security is opt-in: the bundle is useful without an auth layer, and
     * registering a voter that denies everything would break such apps.
     */
    public function testSecurityIsDisabledByDefault(): void
    {
        $container = $this->build(['resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']]]);

        self::assertFalse($container->hasDefinition(TenantPermissionVoter::class));
        self::assertFalse($container->hasDefinition(TenantTokenAssertionListener::class));
    }

    public function testSecurityRegistersTheVoterAndTokenAssertion(): void
    {
        $container = $this->build([
            'resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']],
            'security' => ['enabled' => true, 'membership_provider' => 'app.memberships'],
        ]);

        self::assertTrue($container->getDefinition(TenantPermissionVoter::class)->hasTag('security.voter'));
        self::assertTrue($container->hasDefinition(TenantTokenAssertionListener::class));
    }

    /**
     * Authorization derives from the membership, so there is no safe default.
     */
    public function testSecurityRequiresAMembershipProvider(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('membership_provider');

        $this->build([
            'resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']],
            'security' => ['enabled' => true],
        ]);
    }

    /**
     * The assertion listener must run after the firewall (8), which is the
     * first point where both the tenant and the token exist.
     */
    public function testTokenAssertionRunsAfterTheFirewall(): void
    {
        $container = $this->build([
            'resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']],
            'security' => ['enabled' => true, 'membership_provider' => 'app.memberships'],
        ]);

        $priority = self::priority($container, TenantTokenAssertionListener::class, 'kernel.event_listener');

        self::assertLessThan(8, $priority, 'must run after the firewall authenticates');
    }

    public function testApiSecurityIsDisabledByDefault(): void
    {
        $container = $this->build([
            'resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']],
            'security' => ['enabled' => true, 'membership_provider' => 'app.memberships'],
        ]);

        self::assertFalse($container->hasDefinition(ApiTenantAssertionListener::class));
    }

    public function testApiSecurityCanBeEnabled(): void
    {
        $container = $this->build([
            'resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']],
            'security' => [
                'enabled' => true,
                'membership_provider' => 'app.memberships',
                'api' => ['enabled' => true, 'header_policy' => 'reject'],
            ],
        ]);

        $definition = $container->getDefinition(ApiTenantAssertionListener::class);

        self::assertSame(HeaderPolicy::Reject, $definition->getArgument(3));
        self::assertTrue($definition->getArgument(5), 'tokens without a tenant claim are rejected by default');
    }

    public function testSchemaAuditCommandIsRegistered(): void
    {
        $container = $this->build(['resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']]]);

        self::assertTrue($container->hasDefinition(TenantSchemaAuditor::class));
        self::assertTrue(
            $container->getDefinition(TenantSchemaAuditCommand::class)->hasTag('console.command'),
        );
    }

    public function testCacheIsDisabledByDefault(): void
    {
        $container = $this->build(['resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']]]);

        self::assertFalse($container->hasDefinition(TenantAwareCacheKeyGenerator::class));
    }

    public function testCacheDecoratesTheNamedPools(): void
    {
        $container = $this->build([
            'resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']],
            'cache' => ['enabled' => true, 'pools' => ['app.cache.stats']],
        ]);

        $decorator = $container->getDefinition('app.cache.stats.tenant_aware');
        $decorated = $decorator->getDecoratedService();

        self::assertSame([TenantAwareCachePoolFactory::class, 'decorate'], $decorator->getFactory());
        self::assertNotNull($decorated, 'the definition must decorate the named pool');
        self::assertSame('app.cache.stats', $decorated[0]);
    }

    /**
     * Decorating every pool would namespace Symfony's own system caches per
     * tenant, breaking entries written before any tenant is resolved.
     */
    public function testCacheRequiresAnExplicitPoolList(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('must name at least one pool');

        $this->build([
            'resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']],
            'cache' => ['enabled' => true],
        ]);
    }

    public function testCacheSharedPrefixIsConfigurable(): void
    {
        $container = $this->build([
            'resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']],
            'cache' => ['enabled' => true, 'pools' => ['app.cache'], 'shared_prefix' => 'global'],
        ]);

        self::assertSame(
            'global',
            $container->getDefinition(TenantAwareCacheKeyGenerator::class)->getArgument(1),
        );
    }

    public function testMessengerIsDisabledByDefault(): void
    {
        $container = $this->build(['resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']]]);

        self::assertFalse($container->hasDefinition(TenantMiddleware::class));
    }

    public function testMessengerRegistersTheMiddleware(): void
    {
        $container = $this->build([
            'resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']],
            'messenger' => ['enabled' => true],
        ]);

        $definition = $container->getDefinition(TenantMiddleware::class);

        self::assertTrue($definition->getArgument(2), 'unstamped messages are refused by default');
    }

    public function testMessengerStampRequirementCanBeRelaxed(): void
    {
        $container = $this->build([
            'resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']],
            'messenger' => ['enabled' => true, 'require_stamp' => false],
        ]);

        self::assertFalse($container->getDefinition(TenantMiddleware::class)->getArgument(2));
    }

    public function testIssuerValidationIsDisabledByDefault(): void
    {
        $container = $this->build([
            'resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']],
            'security' => [
                'enabled' => true,
                'membership_provider' => 'app.memberships',
                'api' => ['enabled' => true],
            ],
        ]);

        self::assertFalse($container->hasDefinition(TenantIssuerAssertionListener::class));
    }

    /**
     * The issuer check must reject a token from the wrong provider before the
     * claim check trusts anything inside it.
     */
    public function testIssuerValidationRunsBeforeTheClaimAssertion(): void
    {
        $container = $this->build([
            'resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']],
            'security' => [
                'enabled' => true,
                'membership_provider' => 'app.memberships',
                'api' => ['enabled' => true, 'issuer' => ['enabled' => true]],
            ],
        ]);

        $issuer = self::priority($container, TenantIssuerAssertionListener::class, 'kernel.event_listener');
        $claim = self::priority($container, ApiTenantAssertionListener::class, 'kernel.event_listener');

        self::assertGreaterThan($claim, $issuer);
    }

    public function testIssuerValidationDefaultsToTheEntityProvider(): void
    {
        $container = $this->build([
            'resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']],
            'security' => [
                'enabled' => true,
                'membership_provider' => 'app.memberships',
                'api' => ['enabled' => true, 'issuer' => ['enabled' => true]],
            ],
        ]);

        self::assertSame(
            EntityTenantIssuerProvider::class,
            (string) $container->getAlias(TenantIssuerProviderInterface::class),
        );
    }

    public function testIssuerProviderCanBeReplaced(): void
    {
        $container = $this->build([
            'resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']],
            'security' => [
                'enabled' => true,
                'membership_provider' => 'app.memberships',
                'api' => ['enabled' => true, 'issuer' => ['enabled' => true, 'provider' => 'app.issuers']],
            ],
        ]);

        self::assertSame(
            'app.issuers',
            (string) $container->getAlias(TenantIssuerProviderInterface::class),
        );
    }

    public function testContainerCompiles(): void
    {
        $container = $this->build([
            'resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']],
        ], compile: true);

        self::assertTrue($container->isCompiled());
    }

    private static function priority(ContainerBuilder $container, string $id, string $tag): int
    {
        $attributes = $container->getDefinition($id)->getTag($tag)[0] ?? null;
        self::assertIsArray($attributes);
        self::assertIsInt($attributes['priority'] ?? null);

        return $attributes['priority'];
    }

    public function testAPresetThatTurnsSecurityOnSaysSo(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('enabled by preset: api');

        $this->build(['preset' => 'api']);
    }

    public function testAMissingOptionalPackageIsNamed(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('composer require vendor/missing');

        OptionalPackage::require('multi_tenancy.feature.enabled', 'vendor/missing', 'Vendor\Missing\SomeInterface');
    }

    /**
     * Without DoctrineBundle there is no entity manager to protect, and an
     * application may use only the tenant context.
     */
    public function testThePassesLeaveAnUnrelatedContainerAlone(): void
    {
        $container = new ContainerBuilder();
        $before = array_keys($container->getDefinitions());

        (new TenantFilterPass())->process($container);
        (new TenantDoctrinePass())->process($container);
        (new SharedMiddlewarePass())->process($container);
        (new TenantMessengerPass())->process($container);

        self::assertSame($before, array_keys($container->getDefinitions()));
    }

    /**
     * It is looked up before a tenant is known, so nothing would ever resolve.
     */
    public function testATenantEntityThatIsItselfTenantAwareIsRejected(): void
    {
        $this->expectException(InvalidTenantRegistryException::class);
        $this->expectExceptionMessage('#[TenantShared]');

        $this->build([
            'resolvers' => ['subdomain' => ['enabled' => false]],
            'registry' => ['entity' => TenantAwareTenant::class],
        ]);
    }
}

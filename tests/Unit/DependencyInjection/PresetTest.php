<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Unit\DependencyInjection;

use Feroz\MultiTenancyBundle\DependencyInjection\Configuration;
use Feroz\MultiTenancyBundle\DependencyInjection\Preset;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

/**
 * A preset that overrode explicit configuration would be worse than no preset,
 * so the override guarantee is what most of these tests are about.
 */
#[CoversClass(Configuration::class)]
#[CoversClass(Preset::class)]
final class PresetTest extends TestCase
{
    /**
     * @param array<array-key, mixed> $config
     *
     * @return array<array-key, mixed>
     */
    private function process(array $config): array
    {
        return (new Processor())->processConfiguration(new Configuration(), [$config]);
    }

    /**
     * The friction this exists to remove: an API-first user previously had to
     * disable a resolver they never wanted and set a base domain they have no
     * subdomains for.
     */
    public function testApiPresetNeedsNoSubdomainConfiguration(): void
    {
        $config = $this->process(['preset' => 'api']);

        self::assertFalse(self::value($config, 'resolvers.subdomain.enabled'));
        self::assertNull(self::value($config, 'resolvers.subdomain.base_domain'));
    }

    public function testApiPresetTurnsOnTheApiAssertion(): void
    {
        $config = $this->process(['preset' => 'api']);

        self::assertTrue(self::value($config, 'security.enabled'));
        self::assertTrue(self::value($config, 'security.api.enabled'));
    }

    /**
     * The header resolver is a one-header privilege escalation unless stripped
     * at the edge, and the token claim already covers the API case.
     */
    public function testApiPresetLeavesTheHeaderResolverOff(): void
    {
        self::assertFalse(self::value($this->process(['preset' => 'api']), 'resolvers.header.enabled'));
    }

    public function testWebPresetMatchesTheSubdomainShape(): void
    {
        $config = $this->process(['preset' => 'web']);

        self::assertTrue(self::value($config, 'resolvers.subdomain.enabled'));
        self::assertFalse(self::value($config, 'security.enabled'));
    }

    public function testExplicitConfigurationBeatsThePreset(): void
    {
        $config = $this->process([
            'preset' => 'api',
            'resolvers' => ['subdomain' => ['enabled' => true, 'base_domain' => 'api.example.com']],
            'security' => ['enabled' => false],
        ]);

        self::assertTrue(self::value($config, 'resolvers.subdomain.enabled'), 'user value must win');
        self::assertFalse(self::value($config, 'security.enabled'), 'user value must win');
    }

    public function testExplicitStrategyBeatsThePreset(): void
    {
        $config = $this->process([
            'preset' => 'api',
            'strategy' => 'database',
            'database' => ['dsn_template' => 'mysql://u:p@h/t_%identifier%'],
        ]);

        self::assertSame('database', self::value($config, 'strategy'));
    }

    /**
     * Overriding one key of a nested block must not discard its siblings.
     */
    public function testPartialOverrideKeepsTheRestOfThePreset(): void
    {
        $config = $this->process([
            'preset' => 'api',
            'security' => ['api' => ['header_policy' => 'reject']],
        ]);

        self::assertSame('reject', self::value($config, 'security.api.header_policy'));
        self::assertTrue(self::value($config, 'security.enabled'), 'the sibling key must survive');
        self::assertTrue(self::value($config, 'security.api.enabled'), 'the sibling key must survive');
    }

    public function testNoPresetLeavesTheDefaultsAlone(): void
    {
        $config = $this->process(['resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']]]);

        self::assertNull(self::value($config, 'preset'));
        self::assertTrue(self::value($config, 'resolvers.subdomain.enabled'));
        self::assertFalse(self::value($config, 'security.enabled'));
    }

    public function testAnUnknownPresetIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['preset' => 'nonsense']);
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function value(array $config, string $path): mixed
    {
        $value = $config;

        foreach (explode('.', $path) as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }
}

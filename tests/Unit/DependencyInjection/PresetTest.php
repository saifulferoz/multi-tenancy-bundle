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
#[CoversClass(Preset::class)]
final class PresetTest extends TestCase
{
    /**
     * @param array<array-key, mixed> $config
     *
     * @return array<string, mixed>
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

        self::assertFalse($config['resolvers']['subdomain']['enabled']);
        self::assertNull($config['resolvers']['subdomain']['base_domain']);
    }

    public function testApiPresetTurnsOnTheApiAssertion(): void
    {
        $config = $this->process(['preset' => 'api']);

        self::assertTrue($config['security']['enabled']);
        self::assertTrue($config['security']['api']['enabled']);
    }

    /**
     * The header resolver is a one-header privilege escalation unless stripped
     * at the edge, and the token claim already covers the API case.
     */
    public function testApiPresetLeavesTheHeaderResolverOff(): void
    {
        self::assertFalse($this->process(['preset' => 'api'])['resolvers']['header']['enabled']);
    }

    public function testWebPresetMatchesTheSubdomainShape(): void
    {
        $config = $this->process(['preset' => 'web']);

        self::assertTrue($config['resolvers']['subdomain']['enabled']);
        self::assertFalse($config['security']['enabled']);
    }

    public function testExplicitConfigurationBeatsThePreset(): void
    {
        $config = $this->process([
            'preset' => 'api',
            'resolvers' => ['subdomain' => ['enabled' => true, 'base_domain' => 'api.example.com']],
            'security' => ['enabled' => false],
        ]);

        self::assertTrue($config['resolvers']['subdomain']['enabled'], 'user value must win');
        self::assertFalse($config['security']['enabled'], 'user value must win');
    }

    public function testExplicitStrategyBeatsThePreset(): void
    {
        $config = $this->process([
            'preset' => 'api',
            'strategy' => 'database',
            'database' => ['dsn_template' => 'mysql://u:p@h/t_%identifier%'],
        ]);

        self::assertSame('database', $config['strategy']);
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

        self::assertSame('reject', $config['security']['api']['header_policy']);
        self::assertTrue($config['security']['enabled'], 'the sibling key must survive');
        self::assertTrue($config['security']['api']['enabled'], 'the sibling key must survive');
    }

    public function testNoPresetLeavesTheDefaultsAlone(): void
    {
        $config = $this->process(['resolvers' => ['subdomain' => ['base_domain' => 'app.example.com']]]);

        self::assertNull($config['preset']);
        self::assertTrue($config['resolvers']['subdomain']['enabled']);
        self::assertFalse($config['security']['enabled']);
    }

    public function testAnUnknownPresetIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['preset' => 'nonsense']);
    }
}

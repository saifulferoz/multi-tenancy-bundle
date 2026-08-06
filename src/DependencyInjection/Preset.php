<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\DependencyInjection;

/**
 * Starting points for common deployment shapes.
 *
 * The defaults suit a subdomain-per-tenant web application, which leaves an
 * API-first user configuring things that do not apply: a base domain they have
 * no subdomains for, and a resolver they do not want. Worse, an empty config
 * fails with an error about `subdomain.base_domain` - a resolver they never
 * asked for.
 *
 * A preset only fills in keys the application did not state. Explicit
 * configuration always wins, so a preset can never silently change behaviour
 * someone chose on purpose.
 */
enum Preset: string
{
    /**
     * Token-authenticated API. No subdomain resolution, no session concerns:
     * the tenant comes from the verified token claim, and the assertion
     * listener rejects a token presented against the wrong tenant.
     */
    case Api = 'api';

    /**
     * Subdomain-per-tenant web application. Matches the bundle's own defaults;
     * stated explicitly so the intent is visible in config.
     */
    case Web = 'web';

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    public static function apply(array $config): array
    {
        $name = $config['preset'] ?? null;

        if (!\is_string($name)) {
            return $config;
        }

        $preset = self::tryFrom($name);

        if (null === $preset) {
            // Leave it for the enum node to reject with a proper message.
            return $config;
        }

        return self::merge($preset->defaults(), $config);
    }

    /**
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        return match ($this) {
            self::Api => [
                'strategy' => 'discriminator',
                'resolvers' => [
                    // The token claim is authoritative on an API, so nothing is
                    // inferred from the host. The header resolver stays off:
                    // it is a one-header privilege escalation unless stripped
                    // at the edge, and the claim covers the case anyway.
                    'subdomain' => ['enabled' => false],
                    'explicit' => ['enabled' => true],
                ],
                'security' => [
                    'enabled' => true,
                    'api' => ['enabled' => true],
                ],
            ],
            self::Web => [
                'strategy' => 'discriminator',
                'resolvers' => [
                    'subdomain' => ['enabled' => true],
                    'explicit' => ['enabled' => true],
                ],
            ],
        };
    }

    /**
     * Recursive merge where the application's value always wins.
     *
     * @param array<string, mixed> $defaults
     * @param array<string, mixed> $explicit
     *
     * @return array<string, mixed>
     */
    private static function merge(array $defaults, array $explicit): array
    {
        foreach ($defaults as $key => $value) {
            if (!\array_key_exists($key, $explicit)) {
                $explicit[$key] = $value;

                continue;
            }

            if (\is_array($value) && \is_array($explicit[$key])) {
                /** @var array<string, mixed> $nested */
                $nested = $explicit[$key];
                $explicit[$key] = self::merge($value, $nested);
            }
        }

        return $explicit;
    }
}

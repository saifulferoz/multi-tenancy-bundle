<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tenant;

use Symfony\Component\HttpFoundation\Request;

/**
 * Wraps resolution input so resolvers never depend on Request directly: there is
 * no Request in a console command or a Messenger consumer, and a resolver that
 * requires one cannot be reused there.
 *
 * Deliberately carries no user/token. Tenant resolution runs at kernel.request
 * priority 24, before the firewall (8), so no authenticated user exists yet.
 */
final readonly class ResolutionContext
{
    private function __construct(
        public ?Request $request = null,
        public ?string $explicitIdentifier = null,
        public ResolutionSource $source = ResolutionSource::Http,
    ) {
    }

    public static function fromRequest(Request $request): self
    {
        return new self(request: $request, source: ResolutionSource::Http);
    }

    public static function fromIdentifier(
        string $identifier,
        ResolutionSource $source = ResolutionSource::Console,
    ): self {
        return new self(explicitIdentifier: $identifier, source: $source);
    }

    public static function empty(ResolutionSource $source = ResolutionSource::Console): self
    {
        return new self(source: $source);
    }

    public function isHttp(): bool
    {
        return ResolutionSource::Http === $this->source && null !== $this->request;
    }
}

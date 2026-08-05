<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Command;

use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

final readonly class TenantRunResult
{
    private function __construct(
        public TenantInterface $tenant,
        public bool $successful,
        public ?\Throwable $error = null,
        public float $durationSeconds = 0.0,
    ) {
    }

    public static function success(TenantInterface $tenant, float $duration): self
    {
        return new self($tenant, true, null, $duration);
    }

    public static function failure(TenantInterface $tenant, \Throwable $error, float $duration): self
    {
        return new self($tenant, false, $error, $duration);
    }
}

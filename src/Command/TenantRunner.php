<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Command;

use Feroz\MultiTenancyBundle\Tenant\TenantContextInterface;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;
use Psr\Log\LoggerInterface;

/**
 * Runs a callback once per tenant, collecting results.
 *
 * Deliberately does not stop at the first failure. One tenant with a broken
 * migration must not leave the remaining hundreds unmigrated - that turns a
 * single-tenant problem into an outage for everyone. Failures are collected and
 * reported together, and the caller decides the exit code.
 */
final class TenantRunner
{
    public function __construct(
        private readonly TenantContextInterface $tenantContext,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param iterable<TenantInterface>       $tenants
     * @param callable(TenantInterface): void $work
     *
     * @return list<TenantRunResult>
     */
    public function run(iterable $tenants, callable $work): array
    {
        $results = [];

        foreach ($tenants as $tenant) {
            $started = microtime(true);

            try {
                $this->tenantContext->runFor($tenant, static fn () => $work($tenant));

                $results[] = TenantRunResult::success($tenant, microtime(true) - $started);
            } catch (\Throwable $e) {
                $this->logger?->error('Tenant task failed.', [
                    'tenant' => $tenant->getIdentifier(),
                    'exception' => $e,
                ]);

                $results[] = TenantRunResult::failure($tenant, $e, microtime(true) - $started);
            }
        }

        return $results;
    }

    /**
     * @param list<TenantRunResult> $results
     *
     * @return list<TenantRunResult>
     */
    public static function failures(array $results): array
    {
        return array_values(array_filter($results, static fn (TenantRunResult $r): bool => !$r->successful));
    }
}

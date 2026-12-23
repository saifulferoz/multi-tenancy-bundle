<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Unit\Command;

use Feroz\MultiTenancyBundle\Command\TenantRunner;
use Feroz\MultiTenancyBundle\Command\TenantRunResult;
use Feroz\MultiTenancyBundle\Isolation\NullIsolationStrategy;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use Feroz\MultiTenancyBundle\Tenant\TenantContext;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TenantRunResult::class)]
#[CoversClass(NullIsolationStrategy::class)]
#[CoversClass(Tenant::class)]
#[CoversClass(TenantContext::class)]
#[CoversClass(TenantRunner::class)]
final class TenantRunnerTest extends TestCase
{
    private TenantContext $context;
    private TenantRunner $runner;

    protected function setUp(): void
    {
        $this->context = new TenantContext(new NullIsolationStrategy());
        $this->runner = new TenantRunner($this->context);
    }

    /**
     * @return list<Tenant>
     */
    private function tenants(): array
    {
        return [new Tenant(1, 'acme'), new Tenant(2, 'globex'), new Tenant(3, 'initech')];
    }

    public function testRunsTheCallbackOncePerTenant(): void
    {
        $seen = [];

        $this->runner->run($this->tenants(), static function (TenantInterface $t) use (&$seen): void {
            $seen[] = $t->getIdentifier();
        });

        self::assertSame(['acme', 'globex', 'initech'], $seen);
    }

    public function testEachCallbackRunsInsideItsTenantScope(): void
    {
        $seen = [];

        $this->runner->run($this->tenants(), function () use (&$seen): void {
            $seen[] = $this->context->getTenant()->getIdentifier();
        });

        self::assertSame(['acme', 'globex', 'initech'], $seen);
        self::assertFalse($this->context->hasTenant(), 'scopes must be closed afterwards');
    }

    /**
     * One tenant's broken migration must not leave the rest unmigrated: that
     * turns a single-tenant problem into an outage for everybody.
     */
    public function testAFailingTenantDoesNotStopTheRest(): void
    {
        $seen = [];

        $results = $this->runner->run($this->tenants(), static function (TenantInterface $t) use (&$seen): void {
            $seen[] = $t->getIdentifier();

            if ('globex' === $t->getIdentifier()) {
                throw new \RuntimeException('migration failed');
            }
        });

        self::assertSame(['acme', 'globex', 'initech'], $seen, 'every tenant must be attempted');
        self::assertCount(1, TenantRunner::failures($results));
    }

    public function testResultsRecordSuccessAndFailurePerTenant(): void
    {
        $results = $this->runner->run($this->tenants(), static function (TenantInterface $t): void {
            if ('globex' === $t->getIdentifier()) {
                throw new \RuntimeException('boom');
            }
        });

        self::assertTrue($results[0]->successful);
        self::assertFalse($results[1]->successful);
        self::assertSame('boom', $results[1]->error?->getMessage());
        self::assertTrue($results[2]->successful);
    }

    public function testFailureLeavesNoTenantScopeOpen(): void
    {
        $this->runner->run([new Tenant(1, 'acme')], static function (): void {
            throw new \RuntimeException('boom');
        });

        self::assertFalse($this->context->hasTenant());
    }

    public function testReturnsNoResultsForAnEmptySelection(): void
    {
        self::assertSame([], $this->runner->run([], static fn () => null));
    }

    public function testFailuresHelperReturnsOnlyFailures(): void
    {
        $results = $this->runner->run($this->tenants(), static function (TenantInterface $t): void {
            if ('acme' !== $t->getIdentifier()) {
                throw new \RuntimeException('boom');
            }
        });

        $failures = TenantRunner::failures($results);

        self::assertCount(2, $failures);
        self::assertSame(['globex', 'initech'], array_map(
            static fn ($r): string => $r->tenant->getIdentifier(),
            $failures,
        ));
    }

    public function testInactiveTenantIsReportedAsAFailureRatherThanSkipped(): void
    {
        $results = $this->runner->run(
            [new Tenant(9, 'suspended', active: false)],
            static fn () => null,
        );

        self::assertCount(1, TenantRunner::failures($results));
    }
}

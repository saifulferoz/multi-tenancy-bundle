<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Unit\Tenant;

use Feroz\MultiTenancyBundle\Exception\InactiveTenantException;
use Feroz\MultiTenancyBundle\Exception\NoTenantResolvedException;
use Feroz\MultiTenancyBundle\Isolation\NullIsolationStrategy;
use Feroz\MultiTenancyBundle\Isolation\TenantIsolationStrategyInterface;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use Feroz\MultiTenancyBundle\Tenant\TenantContext;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(InactiveTenantException::class)]
#[CoversClass(NoTenantResolvedException::class)]
#[CoversClass(NullIsolationStrategy::class)]
#[CoversClass(Tenant::class)]
#[CoversClass(TenantContext::class)]
final class TenantContextTest extends TestCase
{
    private Tenant $acme;
    private Tenant $globex;

    protected function setUp(): void
    {
        $this->acme = new Tenant(1, 'acme');
        $this->globex = new Tenant(2, 'globex');
    }

    public function testGetTenantThrowsWhenNoneActive(): void
    {
        $context = new TenantContext(new NullIsolationStrategy());

        $this->expectException(NoTenantResolvedException::class);

        $context->getTenant();
    }

    public function testHasTenantIsFalseInitially(): void
    {
        $context = new TenantContext(new NullIsolationStrategy());

        self::assertFalse($context->hasTenant());
        self::assertNull($context->getTenantOrNull());
    }

    public function testRunForActivatesTenantAndReturnsValue(): void
    {
        $context = new TenantContext(new NullIsolationStrategy());

        $result = $context->runFor($this->acme, fn () => $context->getTenant()->getIdentifier());

        self::assertSame('acme', $result);
    }

    public function testRunForRestoresEmptyStackAfterwards(): void
    {
        $context = new TenantContext(new NullIsolationStrategy());

        $context->runFor($this->acme, static fn () => null);

        self::assertFalse($context->hasTenant());
    }

    public function testRunForNestsAndRestoresOuterTenant(): void
    {
        $context = new TenantContext(new NullIsolationStrategy());
        $seen = [];

        $context->runFor($this->acme, function () use ($context, &$seen): void {
            $seen[] = $context->getTenant()->getIdentifier();

            $context->runFor($this->globex, function () use ($context, &$seen): void {
                $seen[] = $context->getTenant()->getIdentifier();
            });

            $seen[] = $context->getTenant()->getIdentifier();
        });

        self::assertSame(['acme', 'globex', 'acme'], $seen);
    }

    /**
     * The restore must live in a finally block: a callback that throws is the
     * normal case in a request that 500s, and leaving the tenant active would
     * leak it into whatever runs next on the same worker.
     */
    public function testRunForRestoresPreviousTenantWhenCallbackThrows(): void
    {
        $context = new TenantContext(new NullIsolationStrategy());

        try {
            $context->runFor($this->acme, static function (): void {
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException) {
            // expected
        }

        self::assertFalse($context->hasTenant());
    }

    public function testNestedRunForRestoresOuterTenantWhenInnerThrows(): void
    {
        $context = new TenantContext(new NullIsolationStrategy());

        $context->runFor($this->acme, function () use ($context): void {
            try {
                $context->runFor($this->globex, static function (): void {
                    throw new \RuntimeException('boom');
                });
            } catch (\RuntimeException) {
                // expected
            }

            self::assertSame('acme', $context->getTenant()->getIdentifier());
        });

        self::assertFalse($context->hasTenant());
    }

    public function testRunForRejectsInactiveTenant(): void
    {
        $context = new TenantContext(new NullIsolationStrategy());
        $suspended = new Tenant(3, 'suspended', active: false);

        $this->expectException(InactiveTenantException::class);

        $context->runFor($suspended, static fn () => null);
    }

    /**
     * If activate() fails the stack must not claim a tenant that was never
     * really activated: callers would read a tenant whose isolation is not in
     * force, which is precisely an unfiltered-query situation.
     */
    public function testStackIsUnwoundWhenActivateThrows(): void
    {
        $context = new TenantContext(new FailingStrategy());

        try {
            $context->runFor($this->acme, static fn () => null);
        } catch (\RuntimeException) {
            // expected
        }

        self::assertFalse($context->hasTenant());
    }

    public function testPreviousTenantIsReactivatedWhenInnerActivateThrows(): void
    {
        $strategy = new RecordingStrategy(failOn: 'globex');
        $context = new TenantContext($strategy);

        $context->runFor($this->acme, function () use ($context): void {
            try {
                $context->runFor($this->globex, static fn () => null);
            } catch (\RuntimeException) {
                // expected
            }

            self::assertSame('acme', $context->getTenant()->getIdentifier());
        });

        self::assertSame('acme', $strategy->lastActivated);
    }

    public function testARequestCannotEnterASuspendedTenant(): void
    {
        $this->expectException(InactiveTenantException::class);

        (new TenantContext(new NullIsolationStrategy()))->enter(new Tenant(3, 'suspended', active: false));
    }

    public function testLeavingWithNoTenantIsHarmless(): void
    {
        $context = new TenantContext(new NullIsolationStrategy());

        $context->leave();

        self::assertFalse($context->hasTenant());
    }
}

final class FailingStrategy implements TenantIsolationStrategyInterface
{
    public function activate(TenantInterface $tenant): void
    {
        throw new \RuntimeException('cannot activate');
    }

    public function deactivate(): void
    {
    }
}

final class RecordingStrategy implements TenantIsolationStrategyInterface
{
    public ?string $lastActivated = null;

    public function __construct(private readonly ?string $failOn = null)
    {
    }

    public function activate(TenantInterface $tenant): void
    {
        if ($tenant->getIdentifier() === $this->failOn) {
            throw new \RuntimeException('cannot activate');
        }

        $this->lastActivated = $tenant->getIdentifier();
    }

    public function deactivate(): void
    {
    }
}

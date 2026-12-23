<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security;

use Feroz\MultiTenancyBundle\Exception\InactiveTenantException;
use Feroz\MultiTenancyBundle\Exception\NoTenantStampException;
use Feroz\MultiTenancyBundle\Exception\UnknownTenantException;
use Feroz\MultiTenancyBundle\Isolation\NullIsolationStrategy;
use Feroz\MultiTenancyBundle\Messenger\TenantMiddleware;
use Feroz\MultiTenancyBundle\Messenger\TenantStamp;
use Feroz\MultiTenancyBundle\Tenant\Registry\InMemoryTenantRegistry;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use Feroz\MultiTenancyBundle\Tenant\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Tenant propagation across the async boundary.
 *
 * Without it a handler runs under whatever tenant the worker last touched -
 * not "no tenant", but a plausible-looking wrong one, so the handler reads and
 * writes real data belonging to another customer.
 */
#[CoversClass(InactiveTenantException::class)]
#[CoversClass(NoTenantStampException::class)]
#[CoversClass(UnknownTenantException::class)]
#[CoversClass(NullIsolationStrategy::class)]
#[CoversClass(TenantStamp::class)]
#[CoversClass(InMemoryTenantRegistry::class)]
#[CoversClass(Tenant::class)]
#[CoversClass(TenantContext::class)]
#[CoversClass(TenantMiddleware::class)]
final class MessengerTenantPropagationTest extends TestCase
{
    private TenantContext $context;
    private InMemoryTenantRegistry $registry;
    private Tenant $acme;
    private Tenant $globex;

    /** @var list<string|null> */
    private array $handledUnderTenant = [];

    protected function setUp(): void
    {
        $this->acme = new Tenant(1, 'acme');
        $this->globex = new Tenant(2, 'globex');
        $this->registry = new InMemoryTenantRegistry([$this->acme, $this->globex]);
        $this->context = new TenantContext(new NullIsolationStrategy());
        $this->handledUnderTenant = [];
    }

    private function bus(bool $requireStamp = true): MessageBus
    {
        return new MessageBus([
            new TenantMiddleware($this->context, $this->registry, $requireStamp),
            new HandleMessageMiddleware(new HandlersLocator([
                SampleMessage::class => [function (SampleMessage $m): void {
                    $this->handledUnderTenant[] = $this->context->getTenantOrNull()?->getIdentifier();
                }],
            ])),
        ]);
    }

    /**
     * Simulates the transport round trip: dispatch stamps the envelope, the
     * worker later receives it with a ReceivedStamp attached.
     */
    private function consume(Envelope $dispatched): Envelope
    {
        return $this->bus()->dispatch($dispatched->with(new ReceivedStamp('async')));
    }

    public function testDispatchStampsTheActiveTenant(): void
    {
        $envelope = $this->context->runFor(
            $this->acme,
            fn (): Envelope => $this->bus()->dispatch(new SampleMessage()),
        );

        self::assertSame('acme', $envelope->last(TenantStamp::class)?->tenantIdentifier);
    }

    /**
     * The core scenario: the handler must run under the dispatching tenant,
     * not under whatever the worker last touched.
     */
    public function testHandlerRunsUnderTheDispatchingTenant(): void
    {
        // Built rather than dispatched: this bus has no transport, so dispatch
        // would run the handler inline and record the dispatching scope for
        // the wrong reason - masking a broken consumer.
        $stamped = new Envelope(new SampleMessage(), [new TenantStamp('acme')]);

        // The worker is "warm" from a different tenant, as a real one would be.
        $this->context->runFor($this->globex, function () use ($stamped): void {
            $this->consume($stamped);
        });

        self::assertSame(
            ['acme'],
            $this->handledUnderTenant,
            'the handler must run under the stamped tenant, not the worker\'s current one',
        );
    }

    public function testWorkerTenantIsRestoredAfterHandling(): void
    {
        $stamped = new Envelope(new SampleMessage(), [new TenantStamp('acme')]);

        $this->context->runFor($this->globex, function () use ($stamped): void {
            $this->consume($stamped);

            self::assertSame(
                'globex',
                $this->context->getTenant()->getIdentifier(),
                "the message's tenant must not outlive the handler",
            );
        });
    }

    public function testConsecutiveMessagesDoNotLeakBetweenTenants(): void
    {
        // Built directly rather than dispatched: this bus has no transport, so
        // a dispatch would also run the handler and pollute the recording.
        $stamped = static fn (string $t): Envelope => new Envelope(
            new SampleMessage(),
            [new TenantStamp($t)],
        );

        $this->consume($stamped('acme'));
        $this->consume($stamped('globex'));
        $this->consume($stamped('acme'));

        self::assertSame(['acme', 'globex', 'acme'], $this->handledUnderTenant);
    }

    /**
     * A handler running in an arbitrary scope is the failure this exists to
     * prevent, so an unstamped message is refused rather than guessed at.
     */
    public function testUnstampedMessageIsRefusedByDefault(): void
    {
        $this->expectException(NoTenantStampException::class);

        $this->consume(new Envelope(new SampleMessage()));
    }

    public function testUnstampedMessageCanBeAllowedExplicitly(): void
    {
        $bus = $this->bus(requireStamp: false);

        $bus->dispatch((new Envelope(new SampleMessage()))->with(new ReceivedStamp('async')));

        self::assertSame([null], $this->handledUnderTenant, 'handled with no tenant scope');
    }

    /**
     * Queues can be hours deep, so the stamp is an identifier that gets
     * re-resolved rather than a trusted snapshot.
     */
    public function testTenantDeactivatedAfterDispatchIsRejected(): void
    {
        $dispatched = $this->context->runFor(
            $this->acme,
            fn (): Envelope => $this->bus()->dispatch(new SampleMessage()),
        );

        $this->registry = new InMemoryTenantRegistry([
            new Tenant(1, 'acme', active: false),
            $this->globex,
        ]);

        $this->expectException(InactiveTenantException::class);

        $this->consume($dispatched);
    }

    public function testTenantRemovedAfterDispatchIsRejected(): void
    {
        $dispatched = $this->context->runFor(
            $this->acme,
            fn (): Envelope => $this->bus()->dispatch(new SampleMessage()),
        );

        $this->registry = new InMemoryTenantRegistry([$this->globex]);

        $this->expectException(UnknownTenantException::class);

        $this->consume($dispatched);
    }

    public function testDispatchWithNoActiveTenantAddsNoStamp(): void
    {
        $envelope = $this->bus()->dispatch(new SampleMessage());

        self::assertNull($envelope->last(TenantStamp::class));
    }

    /**
     * An explicit stamp lets a job be dispatched deliberately for another
     * tenant, e.g. from an admin context.
     */
    public function testAnExplicitStampIsNotOverwritten(): void
    {
        $envelope = $this->context->runFor(
            $this->acme,
            fn (): Envelope => $this->bus()->dispatch(
                (new Envelope(new SampleMessage()))->with(new TenantStamp('globex')),
            ),
        );

        self::assertSame('globex', $envelope->last(TenantStamp::class)?->tenantIdentifier);
    }

    public function testHandlerFailureStillRestoresTheOuterScope(): void
    {
        $bus = new MessageBus([
            new TenantMiddleware($this->context, $this->registry),
            new HandleMessageMiddleware(new HandlersLocator([
                SampleMessage::class => [static function (): void {
                    throw new \RuntimeException('handler blew up');
                }],
            ])),
        ]);

        $dispatched = (new Envelope(new SampleMessage()))
            ->with(new TenantStamp('acme'))
            ->with(new ReceivedStamp('async'));

        try {
            $bus->dispatch($dispatched);
        } catch (\Throwable) {
            // Messenger wraps handler exceptions; the type is not the point.
        }

        self::assertFalse($this->context->hasTenant(), 'a failed handler must not leave a tenant active');
    }
}

final class SampleMessage
{
}

<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Functional;

use Feroz\MultiTenancyBundle\Exception\NoTenantStampException;
use Feroz\MultiTenancyBundle\Messenger\TenantMiddleware;
use Feroz\MultiTenancyBundle\Messenger\TenantStamp;
use Feroz\MultiTenancyBundle\Tests\Functional\App\CreateInvoice;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class MessengerTest extends FunctionalTestCase
{
    private const array MESSENGER = [
        'transports' => ['async' => 'in-memory://'],
        'routing' => [CreateInvoice::class => 'async'],
    ];

    /**
     * Enabling the option is all an application should have to do.
     */
    public function testAQueuedMessageIsHandledForTheTenantThatSentIt(): void
    {
        $this->bootDiscriminator(['messenger' => ['enabled' => true]], ['messenger' => self::MESSENGER]);

        $this->context()->runFor($this->tenant('globex'), fn (): Envelope => $this->bus()->dispatch(new CreateInvoice('queued')));
        $envelope = $this->queued();
        self::assertSame('globex', $envelope->last(TenantStamp::class)?->tenantIdentifier);

        $this->bus()->dispatch($envelope->with(new ReceivedStamp('async')));

        self::assertSame(
            ['globex invoice', 'queued'],
            $this->context()->runFor($this->tenant('globex'), $this->invoiceTitles(...)),
        );
    }

    public function testAMessageWithNoTenantIsRefused(): void
    {
        $this->bootDiscriminator(['messenger' => ['enabled' => true]], ['messenger' => self::MESSENGER]);

        $this->expectException(NoTenantStampException::class);

        $this->bus()->dispatch(new CreateInvoice('orphan'), [new ReceivedStamp('async')]);
    }

    public function testOnlyTheNamedBusesCarryATenant(): void
    {
        $this->bootDiscriminator(
            ['messenger' => ['enabled' => true, 'buses' => ['command.bus']]],
            ['messenger' => [
                ...self::MESSENGER,
                'default_bus' => 'command.bus',
                'buses' => ['command.bus' => [], 'event.bus' => []],
            ]],
        );

        $this->context()->runFor($this->tenant('acme'), function (): void {
            $this->service(MessageBusInterface::class, 'command.bus')->dispatch(new CreateInvoice('command'));
            $this->service(MessageBusInterface::class, 'event.bus')->dispatch(new CreateInvoice('event'));
        });

        $stamped = array_map(
            static fn (Envelope $envelope): bool => null !== $envelope->last(TenantStamp::class),
            array_values($this->transport()->getSent()),
        );
        self::assertSame([true, false], $stamped);
    }

    public function testAMiddlewareListedByTheApplicationIsNotAddedTwice(): void
    {
        $this->bootDiscriminator(['messenger' => ['enabled' => true]], ['messenger' => [
            ...self::MESSENGER,
            'buses' => ['messenger.bus.default' => ['middleware' => [TenantMiddleware::class]]],
        ]]);

        $this->context()->runFor($this->tenant('acme'), fn (): Envelope => $this->bus()->dispatch(new CreateInvoice('once')));

        self::assertCount(1, $this->queued()->all(TenantStamp::class));
    }

    public function testAnUnknownBusIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"nope.bus"');

        $this->bootDiscriminator(
            ['messenger' => ['enabled' => true, 'buses' => ['nope.bus']]],
            ['messenger' => self::MESSENGER],
        );
    }

    private function bus(): MessageBusInterface
    {
        return $this->service(MessageBusInterface::class, 'messenger.bus.default');
    }

    private function transport(): InMemoryTransport
    {
        return $this->service(InMemoryTransport::class, 'messenger.transport.async');
    }

    private function queued(): Envelope
    {
        $sent = array_values($this->transport()->getSent());
        self::assertCount(1, $sent);

        return $sent[0];
    }
}

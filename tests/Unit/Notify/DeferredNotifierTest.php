<?php

declare(strict_types=1);

namespace Tests\Unit\Notify;

use App\Notify\DeferredNotifier;
use App\Notify\Kind;
use App\Support\AfterResponse;
use PHPUnit\Framework\TestCase;
use Tests\Support\AppointmentFactory;
use Tests\Support\SpyNotifier;

final class DeferredNotifierTest extends TestCase
{
    public function test_notifications_are_queued_and_delivered_when_the_queue_runs(): void
    {
        $spy = new SpyNotifier();
        $queue = new AfterResponse();
        $notifier = new DeferredNotifier($spy, $queue);

        $notifier->notify(Kind::BookingConfirmed, AppointmentFactory::make(id: 1));
        $notifier->notify(Kind::SalonNewBooking, AppointmentFactory::make(id: 1));
        $this->assertSame([], $spy->calls, 'nessun invio durante la richiesta');
        $this->assertSame(2, $queue->pending());

        $queue->run();
        $this->assertSame([Kind::BookingConfirmed, Kind::SalonNewBooking], $spy->kinds());
    }
}

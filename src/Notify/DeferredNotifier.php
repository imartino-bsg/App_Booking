<?php

declare(strict_types=1);

namespace App\Notify;

use App\Booking\Appointment;
use App\Support\AfterResponse;

/** Accoda le notifiche della richiesta: partono dopo l'invio della risposta, senza far aspettare lo SMTP. */
final class DeferredNotifier implements Notifier
{
    public function __construct(
        private readonly Notifier $inner,
        private readonly AfterResponse $queue,
    ) {
    }

    public function notify(Kind $kind, Appointment $a): void
    {
        $this->queue->defer(fn () => $this->inner->notify($kind, $a));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Booking\Appointment;
use App\Notify\Kind;
use App\Notify\Notifier;

final class SpyNotifier implements Notifier
{
    /** @var list<array{Kind, Appointment}> */
    public array $calls = [];

    public function notify(Kind $kind, Appointment $a): void
    {
        $this->calls[] = [$kind, $a];
    }

    /** @return list<Kind> */
    public function kinds(): array
    {
        return array_map(static fn (array $c) => $c[0], $this->calls);
    }

    public function reset(): void
    {
        $this->calls = [];
    }
}

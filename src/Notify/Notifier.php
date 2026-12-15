<?php

declare(strict_types=1);

namespace App\Notify;

use App\Booking\Appointment;

interface Notifier
{
    public function notify(Kind $kind, Appointment $a): void;
}

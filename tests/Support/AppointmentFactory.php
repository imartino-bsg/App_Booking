<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Booking\Appointment;
use App\Booking\AppointmentService;
use DateTimeImmutable;
use DateTimeZone;

final class AppointmentFactory
{
    public static function make(
        int $id = 7,
        ?string $phone = '+393331234567',
        ?string $email = 'anna@example.com',
        bool $sendEmails = true,
        string $start = '2026-12-16 10:00',
        string $end = '2026-12-16 11:15',
        string $source = 'online',
    ): Appointment {
        $tz = new DateTimeZone('Europe/Rome');
        return new Appointment(
            $id, 1, null, 'Anna Rossi', $phone, $email,
            new DateTimeImmutable($start, $tz), new DateTimeImmutable($end, $tz),
            $source, 'confirmed', $sendEmails, null,
            [new AppointmentService(1, 'Taglio', 45, 3000), new AppointmentService(2, 'Piega', 30, null)]
        );
    }
}

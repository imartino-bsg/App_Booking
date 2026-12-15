<?php

declare(strict_types=1);

namespace App\Booking;

/** Servizio di un appuntamento, copiato al momento della prenotazione. */
final class AppointmentService
{
    public function __construct(
        public readonly ?int $serviceId,
        public readonly string $name,
        public readonly int $durationMinutes,
        public readonly ?int $priceFromCents,
    ) {
    }
}

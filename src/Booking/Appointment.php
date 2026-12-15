<?php

declare(strict_types=1);

namespace App\Booking;

use DateTimeImmutable;

final class Appointment
{
    /** @param array<AppointmentService> $services */
    public function __construct(
        public readonly int $id,
        public readonly int $operatorId,
        public readonly ?int $customerId,
        public readonly string $customerName,
        public readonly ?string $customerPhone,
        public readonly ?string $customerEmail,
        public readonly DateTimeImmutable $start,
        public readonly DateTimeImmutable $end,
        public readonly string $source,
        public readonly string $status,
        public readonly bool $sendEmails,
        public readonly ?string $notes,
        public readonly array $services,
    ) {
    }
}

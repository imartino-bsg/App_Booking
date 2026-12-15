<?php

declare(strict_types=1);

namespace App\Booking;

use DateTimeImmutable;

final class ManualAppointment
{
    /** @param array<int> $serviceIds */
    public function __construct(
        public readonly int $operatorId,
        public readonly array $serviceIds,
        public readonly DateTimeImmutable $start,
        public readonly ?int $durationOverride,
        public readonly string $customerName,
        public readonly ?string $phone,
        public readonly ?string $email,
        public readonly bool $sendEmails,
        public readonly ?string $notes,
    ) {
    }
}

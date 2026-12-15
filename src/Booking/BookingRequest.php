<?php

declare(strict_types=1);

namespace App\Booking;

use DateTimeImmutable;

final class BookingRequest
{
    /**
     * @param array<int> $serviceIds
     * @param int|null $operatorId null = nessuna preferenza
     */
    public function __construct(
        public readonly array $serviceIds,
        public readonly ?int $operatorId,
        public readonly DateTimeImmutable $start,
    ) {
    }
}

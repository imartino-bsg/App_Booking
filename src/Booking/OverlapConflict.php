<?php

declare(strict_types=1);

namespace App\Booking;

use RuntimeException;

final class OverlapConflict extends RuntimeException
{
    /** @param array<Appointment> $conflicts */
    public function __construct(public readonly array $conflicts)
    {
        parent::__construct('L\'appuntamento si sovrappone a uno esistente.');
    }
}

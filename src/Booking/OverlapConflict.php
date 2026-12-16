<?php

declare(strict_types=1);

namespace App\Booking;

use App\Schedule\Closure;
use RuntimeException;

/** Appuntamento del salone che si sovrappone ad altri appuntamenti o cade in blocchi/chiusure (U2). */
final class OverlapConflict extends RuntimeException
{
    /**
     * @param array<Appointment> $conflicts
     * @param array<Closure> $blocks blocchi dell'operatore e chiusure del salone toccati
     */
    public function __construct(public readonly array $conflicts, public readonly array $blocks = [])
    {
        parent::__construct('L\'appuntamento si sovrappone a uno esistente o a una fascia bloccata.');
    }
}

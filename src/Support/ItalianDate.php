<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;

final class ItalianDate
{
    private const DAYS = ['domenica', 'lunedì', 'martedì', 'mercoledì', 'giovedì', 'venerdì', 'sabato'];
    private const MONTHS = [
        1 => 'gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno',
        'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre',
    ];

    /** Es. "martedì 16 dicembre 2026". */
    public static function long(DateTimeImmutable $d): string
    {
        return sprintf(
            '%s %d %s %d',
            self::DAYS[(int) $d->format('w')],
            (int) $d->format('j'),
            self::MONTHS[(int) $d->format('n')],
            (int) $d->format('Y')
        );
    }

    /** Es. "16/12". */
    public static function short(DateTimeImmutable $d): string
    {
        return $d->format('d/m');
    }

    /** Es. "10:00". */
    public static function time(DateTimeImmutable $d): string
    {
        return $d->format('H:i');
    }
}

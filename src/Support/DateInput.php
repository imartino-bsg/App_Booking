<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;

/** Date arrivate da form e query string. */
final class DateInput
{
    /** Data YYYY-MM-DD esistente, alla mezzanotte del fuso indicato; altrimenti (anche se non è una stringa) null. */
    public static function day(mixed $raw, DateTimeZone $tz): ?DateTimeImmutable
    {
        if (!is_string($raw) || preg_match('/^\d{4}-\d{2}-\d{2}\z/', $raw) !== 1) {
            return null;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $tz);

        return $d !== false && $d->format('Y-m-d') === $raw ? $d : null;
    }
}

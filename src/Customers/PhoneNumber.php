<?php

declare(strict_types=1);

namespace App\Customers;

final class PhoneNumber
{
    private const DEFAULT_PREFIX = '39';

    /** Forma canonica "+<prefisso><numero>"; senza prefisso si assume +39; null se non plausibile. */
    public static function normalize(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '' || preg_match('/^\+?[\d\s().\/-]+$/', $raw) !== 1) {
            return null;
        }
        $digits = preg_replace('/\D/', '', $raw);
        if (str_starts_with($raw, '+')) {
            $international = $digits;
        } elseif (str_starts_with($digits, '00')) {
            $international = substr($digits, 2);
        } else {
            $international = self::DEFAULT_PREFIX . $digits;
        }
        $length = strlen($international);
        if (strlen($digits) < 6 || $length > 15 || ($international !== '' && $international[0] === '0')) {
            return null;
        }
        return '+' . $international;
    }

    /** Solo cifre (senza "+"), come richiesto da wa.me. */
    public static function digits(string $normalized): string
    {
        return ltrim($normalized, '+');
    }
}

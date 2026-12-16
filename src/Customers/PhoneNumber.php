<?php

declare(strict_types=1);

namespace App\Customers;

final class PhoneNumber
{
    private const DEFAULT_PREFIX = '39';
    /** Cifre minime del numero dopo il prefisso internazionale. */
    private const MIN_NATIONAL = 6;

    /**
     * Forma canonica "+<prefisso><numero>"; senza prefisso si assume +39; null se non plausibile.
     *
     * Regole: almeno 6 cifre dopo il prefisso internazionale (+39 conta 2 cifre; un prefisso straniero, di lunghezza
     * ignota, almeno 1); cifre senza "+"/"00" che iniziano per 39 e sono lunghe 11–13 sono già internazionali
     * (un numero italiano senza prefisso non supera le 10 cifre se inizia per 3); "(0)" dopo un prefisso straniero
     * si toglie, dopo +39 resta (lo 0 dei fissi italiani si compone anche dall'estero).
     */
    public static function normalize(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '' || preg_match('/^\+?[\d\s().\/-]+$/', $raw) !== 1) {
            return null;
        }
        if (preg_match('/^(?:\+|00)\s*(\d{1,3})[\s.-]*\(\s*0\s*\)/', $raw, $m) === 1 && $m[1] !== self::DEFAULT_PREFIX) {
            $raw = (string) preg_replace('/\(\s*0\s*\)/', '', $raw, 1);
        }
        $digits = (string) preg_replace('/\D/', '', $raw);
        if (str_starts_with($raw, '+')) {
            $international = $digits;
        } elseif (str_starts_with($digits, '00')) {
            $international = substr($digits, 2);
        } elseif (str_starts_with($digits, self::DEFAULT_PREFIX) && strlen($digits) >= 11 && strlen($digits) <= 13) {
            $international = $digits;
        } else {
            $international = self::DEFAULT_PREFIX . $digits;
        }
        $prefixLength = str_starts_with($international, self::DEFAULT_PREFIX) ? strlen(self::DEFAULT_PREFIX) : 1;
        if (strlen($international) - $prefixLength < self::MIN_NATIONAL
            || strlen($international) > 15
            || ($international !== '' && $international[0] === '0')) {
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

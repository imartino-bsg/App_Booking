<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Schema della richiesta originale del visitatore, anche dietro un proxy che termina il TLS: HTTPS diretto
 * (diverso da "" e "off"), oppure il primo valore di X-Forwarded-Proto o il proto del primo elemento di Forwarded
 * (RFC 7239). Il primo valore è quello aggiunto dal proxy più vicino al visitatore. Maiuscole indifferenti.
 */
final class OriginalScheme
{
    /** @param array<string, mixed> $server di solito $_SERVER */
    public static function isHttps(array $server): bool
    {
        if (!in_array(strtolower(trim((string) ($server['HTTPS'] ?? ''))), ['', 'off'], true)) {
            return true;
        }

        return self::xForwardedProto($server) === 'https' || self::forwardedProto($server) === 'https';
    }

    /** La richiesta è passata da un proxy che dichiara lo schema (X-Forwarded-Proto o Forwarded non vuoti). */
    public static function isForwarded(array $server): bool
    {
        return trim((string) ($server['HTTP_X_FORWARDED_PROTO'] ?? '')) !== ''
            || trim((string) ($server['HTTP_FORWARDED'] ?? '')) !== '';
    }

    /** @param array<string, mixed> $server */
    private static function xForwardedProto(array $server): string
    {
        $first = explode(',', (string) ($server['HTTP_X_FORWARDED_PROTO'] ?? ''))[0];

        return strtolower(trim($first));
    }

    /** @param array<string, mixed> $server */
    private static function forwardedProto(array $server): string
    {
        $first = explode(',', (string) ($server['HTTP_FORWARDED'] ?? ''))[0];
        foreach (explode(';', $first) as $pair) {
            $parts = explode('=', $pair, 2);
            if (count($parts) === 2 && strtolower(trim($parts[0])) === 'proto') {
                return strtolower(trim(trim($parts[1]), '"'));
            }
        }

        return '';
    }
}

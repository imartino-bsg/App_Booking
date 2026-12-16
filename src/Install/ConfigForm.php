<?php

declare(strict_types=1);

namespace App\Install;

/**
 * Validazione dei campi di configurazione comuni alla procedura guidata (passi 4–6) e alla sezione tecnica:
 * salone, email (SMTP) e Google. Ogni metodo restituisce la porzione di config pronta da salvare, i valori
 * da rimostrare nel form (mai i segreti) e gli errori per campo.
 */
final class ConfigForm
{
    public const FONTS = ['moderno' => 'Moderno', 'elegante' => 'Elegante', 'classico' => 'Classico'];
    public const SECURITY = ['ssl' => 'SSL/TLS (di solito porta 465)', 'tls' => 'STARTTLS (di solito porta 587)', '' => 'Nessuna'];
    public const DEFAULT_TIMEZONE = 'Europe/Rome';

    /**
     * @param array<string,mixed> $in corpo del form
     * @return array{config:array<string,array<string,mixed>>, old:array<string,string>, errors:array<string,string>}
     */
    public static function salon(array $in): array
    {
        $old = [];
        foreach (['salon_name', 'color_primary', 'color_accent', 'font', 'base_url', 'timezone'] as $f) {
            $old[$f] = self::str($in, $f);
        }
        $old['base_url'] = rtrim($old['base_url'], '/');
        $errors = [];
        if ($old['salon_name'] === '') {
            $errors['salon_name'] = 'Inserisci il nome del salone.';
        } elseif (mb_strlen($old['salon_name']) > 120) {
            $errors['salon_name'] = 'Il nome può avere al massimo 120 caratteri.';
        }
        foreach (['color_primary', 'color_accent'] as $f) {
            if (preg_match('/^#[0-9a-fA-F]{6}$/', $old[$f]) !== 1) {
                $errors[$f] = 'Il colore deve essere nel formato #rrggbb.';
            }
        }
        if (!isset(self::FONTS[$old['font']])) {
            $errors['font'] = 'Scegli uno dei font proposti.';
        }
        if (!self::validBaseUrl($old['base_url'])) {
            $errors['base_url'] = "L'indirizzo deve iniziare con http:// o https://.";
        }
        if (!in_array($old['timezone'], timezone_identifiers_list(), true)) {
            $errors['timezone'] = 'Fuso orario non valido.';
        }

        return [
            'config' => [
                'branding' => [
                    'salon_name' => $old['salon_name'],
                    'color_primary' => strtolower($old['color_primary']),
                    'color_accent' => strtolower($old['color_accent']),
                    'font' => $old['font'],
                ],
                'app' => ['base_url' => $old['base_url'], 'timezone' => $old['timezone']],
            ],
            'old' => $old,
            'errors' => $errors,
        ];
    }

    /**
     * @param array<string,mixed> $in corpo del form
     * @param string $currentPass password già salvata: un campo password vuoto la mantiene
     * @return array{config:array<string,array<string,mixed>>, old:array<string,string>, errors:array<string,string>}
     */
    public static function smtp(array $in, string $currentPass): array
    {
        $old = [];
        foreach (['smtp_host', 'smtp_port', 'smtp_secure', 'smtp_user', 'smtp_from_email', 'smtp_from_name'] as $f) {
            $old[$f] = self::str($in, $f);
        }
        $pass = is_string($in['smtp_pass'] ?? null) && $in['smtp_pass'] !== '' ? $in['smtp_pass'] : $currentPass;
        $errors = [];
        if ($old['smtp_host'] === '') {
            $errors['smtp_host'] = 'Inserisci il server SMTP.';
        } elseif (preg_match('/^[A-Za-z0-9.-]{1,190}$/', $old['smtp_host']) !== 1) {
            $errors['smtp_host'] = 'Server SMTP non valido.';
        }
        $port = ctype_digit($old['smtp_port']) ? (int) $old['smtp_port'] : 0;
        if ($port < 1 || $port > 65535) {
            $errors['smtp_port'] = 'La porta deve essere un numero tra 1 e 65535.';
        }
        if (!array_key_exists($old['smtp_secure'], self::SECURITY)) {
            $errors['smtp_secure'] = 'Scegli il tipo di sicurezza.';
        }
        if (mb_strlen($old['smtp_user']) > 190) {
            $errors['smtp_user'] = 'Il testo può avere al massimo 190 caratteri.';
        }
        if (filter_var($old['smtp_from_email'], FILTER_VALIDATE_EMAIL) === false) {
            $errors['smtp_from_email'] = 'Email non valida.';
        }
        if (mb_strlen($old['smtp_from_name']) > 120 || preg_match('/[\r\n]/', $old['smtp_from_name']) === 1) {
            $errors['smtp_from_name'] = 'Il nome può avere al massimo 120 caratteri, su una riga.';
        }

        return [
            'config' => ['smtp' => [
                'host' => $old['smtp_host'],
                'port' => $port,
                'secure' => $old['smtp_secure'],
                'user' => $old['smtp_user'],
                'pass' => $pass,
                'from_email' => $old['smtp_from_email'],
                'from_name' => $old['smtp_from_name'],
            ]],
            'old' => $old,
            'errors' => $errors,
        ];
    }

    /**
     * @param array<string,mixed> $in corpo del form
     * @param string $currentSecret secret già salvato: un campo vuoto lo mantiene
     * @return array{config:array<string,array<string,mixed>>, old:array<string,string>, errors:array<string,string>}
     */
    public static function google(array $in, string $currentSecret): array
    {
        if (self::str($in, 'google_remove') === '1') {
            // "Rimuovi credenziali Google": client ID e secret tolti insieme; l'accesso dei clienti con Google resta
            // spento finché non se ne inseriscono di nuove.
            return ['config' => ['google' => ['client_id' => '', 'client_secret' => '']], 'old' => ['google_client_id' => ''], 'errors' => []];
        }
        $old = ['google_client_id' => self::str($in, 'google_client_id')];
        $given = self::str($in, 'google_client_secret');
        $secret = $given !== '' ? $given : $currentSecret;
        $errors = [];
        if (preg_match('/^[A-Za-z0-9._-]{0,255}$/', $old['google_client_id']) !== 1) {
            $errors['google_client_id'] = 'Client ID non valido: copialo dalla console di Google Cloud.';
        } elseif (preg_match('/^[A-Za-z0-9._-]{0,255}$/', $secret) !== 1) {
            $errors['google_client_secret'] = 'Client secret non valido: copialo dalla console di Google Cloud.';
        } elseif (($old['google_client_id'] === '') !== ($secret === '')) {
            $errors['google_client_id'] = 'Inserisci sia il client ID sia il client secret, oppure lasciali entrambi vuoti.';
        }

        return [
            'config' => ['google' => ['client_id' => $old['google_client_id'], 'client_secret' => $secret]],
            'old' => $old,
            'errors' => $errors,
        ];
    }

    /**
     * Valori da mostrare nel form a partire da una config (o da sue porzioni): mai password né secret.
     * @param array<string,mixed> $config
     * @return array<string,string>
     */
    public static function formValues(array $config): array
    {
        $get = static function (string $section, string $key, string $default = '') use ($config): string {
            $v = $config[$section][$key] ?? $default;

            return is_scalar($v) ? (string) $v : $default;
        };

        return [
            'salon_name' => $get('branding', 'salon_name'),
            'color_primary' => $get('branding', 'color_primary', '#1f2937'),
            'color_accent' => $get('branding', 'color_accent', '#d4a373'),
            'font' => $get('branding', 'font', 'moderno'),
            'base_url' => $get('app', 'base_url'),
            'timezone' => $get('app', 'timezone', self::DEFAULT_TIMEZONE),
            'smtp_host' => $get('smtp', 'host'),
            'smtp_port' => $get('smtp', 'port', '465'),
            'smtp_secure' => $get('smtp', 'secure', 'ssl'),
            'smtp_user' => $get('smtp', 'user'),
            'smtp_from_email' => $get('smtp', 'from_email'),
            'smtp_from_name' => $get('smtp', 'from_name'),
            'google_client_id' => $get('google', 'client_id'),
        ];
    }

    public static function redirectUri(string $baseUrl): string
    {
        return rtrim($baseUrl, '/') . '/auth/google/callback';
    }

    private static function validBaseUrl(string $url): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false || mb_strlen($url) > 190) {
            return false;
        }
        $parts = parse_url($url);

        return is_array($parts)
            && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            && ($parts['host'] ?? '') !== ''
            && !isset($parts['query']) && !isset($parts['fragment']) && !isset($parts['user']);
    }

    /** @param array<string,mixed> $in */
    private static function str(array $in, string $key): string
    {
        $v = $in[$key] ?? '';

        return is_string($v) ? trim($v) : '';
    }
}

<?php

declare(strict_types=1);

namespace App\Auth;

use RuntimeException;

final class CurlHttpClient implements HttpClient
{
    private const TIMEOUT = 10;

    public function postForm(string $url, array $fields): array
    {
        return $this->request($url, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($fields),
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        ]);
    }

    public function getJson(string $url, array $headers = []): array
    {
        $lines = ['Accept: application/json'];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        return $this->request($url, [CURLOPT_HTTPHEADER => $lines]);
    }

    /**
     * @param array<int,mixed> $options
     * @return array<string,mixed>
     */
    private function request(string $url, array $options): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('curl non inizializzabile');
        }
        curl_setopt_array($ch, $options + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($body === false) {
            throw new RuntimeException('Richiesta HTTP fallita: ' . $error);
        }
        if ($status >= 400) {
            throw new RuntimeException("Risposta HTTP {$status} da " . parse_url($url, PHP_URL_HOST));
        }
        $data = json_decode((string) $body, true);
        if (!is_array($data)) {
            throw new RuntimeException('Risposta non JSON da ' . parse_url($url, PHP_URL_HOST));
        }

        return $data;
    }
}

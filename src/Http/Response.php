<?php

declare(strict_types=1);

namespace App\Http;

final class Response
{
    /** Header di sicurezza di ogni risposta: niente pagine dentro iframe di altri siti, niente MIME sniffing, referrer solo interno. */
    public const SECURITY_HEADERS = [
        'X-Frame-Options' => 'SAMEORIGIN',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'same-origin',
    ];

    /** @param array<string,string> $headers */
    public function __construct(
        public readonly int $status = 200,
        public readonly string $body = '',
        public readonly array $headers = [],
    ) {
    }

    public static function html(string $body, int $status = 200): self
    {
        return new self($status, $body, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /** @param array<mixed> $data */
    public static function json(array $data, int $status = 200): self
    {
        return new self(
            $status,
            json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ['Content-Type' => 'application/json; charset=utf-8'],
        );
    }

    public static function redirect(string $to, int $status = 302): self
    {
        return new self($status, '', ['Location' => $to]);
    }

    /**
     * Aggiunge gli header di sicurezza mancanti; quelli già impostati dal controller restano (nomi confrontati
     * senza badare a maiuscole e minuscole). Con una Content-Security-Policy che contiene frame-ancestors
     * (vedi allowFraming) X-Frame-Options non viene aggiunto: deciderebbe al posto suo.
     */
    public function withSecurityHeaders(): self
    {
        $headers = $this->headers;
        $frameAncestors = str_contains(strtolower($this->header('Content-Security-Policy') ?? ''), 'frame-ancestors');
        foreach (self::SECURITY_HEADERS as $name => $value) {
            if ($this->header($name) !== null || ($name === 'X-Frame-Options' && $frameAncestors)) {
                continue;
            }
            $headers[$name] = $value;
        }

        return new self($this->status, $this->body, $headers);
    }

    /**
     * Permette di mostrare la risposta dentro iframe delle origini indicate (es. il widget sul sito del salone):
     * toglie X-Frame-Options e imposta frame-ancestors 'self' più le origini nella Content-Security-Policy.
     * @param list<string> $origins origini complete come https://www.esempio.it (schema, host e porta facoltativa)
     * @throws \InvalidArgumentException per valori che non sono origini
     */
    public function allowFraming(array $origins): self
    {
        foreach ($origins as $o) {
            if (!is_string($o) || preg_match('#^https?://[A-Za-z0-9.-]+(:\d{1,5})?$#D', $o) !== 1) {
                throw new \InvalidArgumentException('Origine non valida per frame-ancestors: ' . (is_string($o) ? $o : gettype($o)));
            }
        }
        $directive = trim("frame-ancestors 'self' " . implode(' ', $origins));
        $headers = [];
        $csp = null;
        foreach ($this->headers as $name => $value) {
            $lower = strtolower($name);
            if ($lower === 'x-frame-options') {
                continue;
            }
            if ($lower === 'content-security-policy') {
                $csp = $name;
                $value = rtrim(trim($value), ';') . '; ' . $directive;
            }
            $headers[$name] = $value;
        }
        if ($csp === null) {
            $headers['Content-Security-Policy'] = $directive;
        }

        return new self($this->status, $this->body, $headers);
    }

    /** Valore di un header, nome senza distinzione tra maiuscole e minuscole. */
    public function header(string $name): ?string
    {
        foreach ($this->headers as $n => $v) {
            if (strcasecmp($n, $name) === 0) {
                return $v;
            }
        }

        return null;
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        echo $this->body;
    }
}

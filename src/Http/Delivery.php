<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Invio della risposta prima del lavoro in coda (pseudo-cron): con PHP-FPM o LiteSpeed la connessione si chiude
 * con *_finish_request(); altrimenti si dice al browser quanto è lungo il corpo e che la connessione si chiude.
 */
final class Delivery
{
    /** @param string|null $finisher funzione che chiude la connessione (fastcgi_/litespeed_finish_request) */
    public function __construct(
        private readonly ?string $finisher,
        private readonly bool $compression,
    ) {
    }

    public static function fromEnvironment(): self
    {
        return new self(
            self::finisher('function_exists'),
            self::compressionEnabled((string) ini_get('zlib.output_compression')),
        );
    }

    /** @param callable(string):bool $exists */
    public static function finisher(callable $exists): ?string
    {
        foreach (['fastcgi_finish_request', 'litespeed_finish_request'] as $f) {
            if ($exists($f)) {
                return $f;
            }
        }

        return null;
    }

    /** zlib.output_compression vale On/Off, 1/0 o la dimensione del buffer in byte. */
    public static function compressionEnabled(string $ini): bool
    {
        $ini = strtolower(trim($ini));

        return $ini !== '' && $ini !== 'off' && $ini !== '0';
    }

    /**
     * Senza *_finish_request il browser chiude la pagina quando ha ricevuto Content-Length byte. Con la compressione
     * di zlib i byte inviati non sono quelli del corpo: niente Content-Length (resta Connection: close). Per HEAD
     * il corpo è vuoto e una lunghezza 0 sarebbe falsa.
     */
    public function prepare(Response $r, string $method): Response
    {
        if ($this->finisher !== null) {
            return $r;
        }
        $extra = ['Connection' => 'close'];
        if (!$this->compression && strtoupper($method) !== 'HEAD') {
            $extra['Content-Length'] = (string) strlen($r->body);
        }

        return new Response($r->status, $r->body, $r->headers + $extra);
    }

    /** Chiude la connessione col visitatore; il processo continua. */
    public function finish(): void
    {
        if ($this->finisher !== null) {
            ($this->finisher)();

            return;
        }
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        flush();
    }
}

<?php

declare(strict_types=1);

namespace App\Http;

use Closure;
use Throwable;

/**
 * Risposta per gli errori non gestiti: l'eccezione finisce nel registro degli errori di PHP, il visitatore vede solo
 * un messaggio breve (JSON per le chiamate dalle pagine). La pagina è scritta qui e non in un template: deve
 * funzionare anche quando è la vista stessa, la configurazione o il database a non funzionare.
 */
final class ErrorPage
{
    private const MESSAGE = 'Si è verificato un errore. Riprova tra poco.';

    /** @param (Closure(string):void)|null $log predefinito error_log */
    public static function response(Throwable $e, string $path, ?Closure $log = null): Response
    {
        ($log ?? static function (string $m): void {
            error_log($m);
        })(self::describe($e, $path));

        if (self::isApi($path)) {
            $json = Response::json(['error' => 'Errore interno.'], 500);

            return new Response(500, $json->body, $json->headers + ['Cache-Control' => 'no-store']);
        }

        return new Response(500, self::html(), [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** Percorso relativo all'app (senza la sottocartella): /api/... e /admin/api/... rispondono in JSON. */
    private static function isApi(string $path): bool
    {
        return str_starts_with($path, '/api/') || str_starts_with($path, '/admin/api/');
    }

    /** Classe, messaggio e posizione di ogni eccezione della catena; niente stack trace, che può contenere argomenti. */
    private static function describe(Throwable $e, string $path): string
    {
        $parts = [];
        for ($t = $e; $t !== null; $t = $t->getPrevious()) {
            $parts[] = sprintf('%s: %s in %s:%d', $t::class, $t->getMessage(), $t->getFile(), $t->getLine());
        }

        return 'Errore non gestito su ' . $path . ' - ' . implode(' | causato da: ', $parts);
    }

    private static function html(): string
    {
        return '<!DOCTYPE html>' . "\n"
            . '<html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>Errore</title></head>'
            . '<body style="font-family:sans-serif;max-width:32rem;margin:4rem auto;padding:0 1rem;text-align:center">'
            . '<p>' . self::MESSAGE . '</p></body></html>' . "\n";
    }
}

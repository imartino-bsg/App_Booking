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
    /** Errori fatali che non diventano eccezioni (memoria o tempo esauriti, errori di compilazione). */
    private const FATAL = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR];

    /** @param (Closure(string):void)|null $log predefinito error_log */
    public static function response(Throwable $e, string $path, ?Closure $log = null): Response
    {
        ($log ?? static function (string $m): void {
            error_log($m);
        })(self::describe($e, $path));

        return self::page($path);
    }

    /**
     * Pagina per un errore fatale visto dal gestore di chiusura: solo per i tipi fatali e solo se non è già partito
     * niente verso il visitatore. PHP ha già scritto l'errore nel suo registro.
     * @param array{type:int,message:string,file:string,line:int}|null $error come error_get_last()
     */
    public static function forFatalError(?array $error, bool $headersSent, string $path): ?Response
    {
        if ($error === null || $headersSent || !in_array($error['type'], self::FATAL, true)) {
            return null;
        }

        return self::page($path);
    }

    /** @param Closure():string $path percorso della richiesta in corso (noto solo dopo averla letta) */
    public static function registerFatalHandler(Closure $path): void
    {
        register_shutdown_function(static function () use ($path): void {
            $response = self::forFatalError(error_get_last(), headers_sent(), $path());
            if ($response === null) {
                return;
            }
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            $response->send();
        });
    }

    private static function page(string $path): Response
    {
        if (self::isApi($path)) {
            $json = Response::json(['error' => 'Errore interno.'], 500);

            return (new Response(500, $json->body, $json->headers + ['Cache-Control' => 'no-store']))->withSecurityHeaders();
        }

        return (new Response(500, self::html(), [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]))->withSecurityHeaders();
    }

    /**
     * Percorso relativo all'app (senza la sottocartella): /api/... e /admin/api/... rispondono in JSON.
     * Unica regola, usata anche dalle risposte 404/405 dell'app.
     */
    public static function isApi(string $path): bool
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

<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli-server') {
    $p = parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (is_string($p) && str_starts_with($p, '/assets/') && is_file(__DIR__ . $p)) {
        return false;
    }
}

// Gli errori finiscono nel registro di PHP, mai nella pagina: niente percorsi, query o credenziali al visitatore.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

require __DIR__ . '/vendor/autoload.php';

$app = null;
$installed = false;
$path = '/';
// Errori fatali che non sono eccezioni (memoria o tempo esauriti): stessa pagina 500, se non è già partito niente.
App\Http\ErrorPage::registerFatalHandler(static function () use (&$path): string {
    return $path;
});
$method = 'GET';
try {
    $request = App\Http\Request::fromGlobals();
    $path = $request->path;
    $method = $request->method;
    $config = App\Config\InstallConfig::load(__DIR__ . '/data/config.php');
    $app = new App\App($config, __DIR__);
    $response = $app->handle($request);
    $installed = $config->isInstalled();
    // Libera il lock di sessione: la prossima richiesta dello stesso visitatore non aspetta il pseudo-cron.
    $app->closeSession();
} catch (Throwable $e) {
    $response = App\Http\ErrorPage::response($e, $path);
    $installed = false; // dopo un errore niente pseudo-cron
}

// Il visitatore deve avere la pagina subito: chiudiamo la connessione prima delle email accodate e del pseudo-cron.
// Le email partono anche dopo un errore: la prenotazione che le ha accodate può essere già salvata.
$deferred = $app !== null && $app->afterResponse()->pending() > 0;
$background = $installed || $deferred;
$delivery = App\Http\Delivery::fromEnvironment();
if ($background) {
    ignore_user_abort(true);
    $response = $delivery->prepare($response, $method);
}
$response->send();

if ($background && $app !== null) {
    try {
        $delivery->finish();
        // Il limite di tempo dell'hosting (spesso 30 s) vale anche dopo la risposta: email e promemoria via SMTP ne
        // chiedono di più. Alcuni hosting disabilitano set_time_limit: in quel caso resta il limite del server.
        @set_time_limit(120);
        $app->afterResponse()->run();
    } catch (Throwable $e) {
        error_log('Dopo la risposta: ' . $e->getMessage());
    }
    if ($installed) {
        try {
            $app->pseudoCron()->maybeRun($app->clock()->now());
        } catch (Throwable $e) {
            error_log('Pseudo-cron: ' . $e->getMessage());
        }
    }
}

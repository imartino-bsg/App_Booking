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
try {
    $request = App\Http\Request::fromGlobals();
    $path = $request->path;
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

// Il visitatore deve avere la pagina subito: chiudiamo la connessione prima del pseudo-cron.
$canFinish = function_exists('fastcgi_finish_request');
if ($installed) {
    ignore_user_abort(true);
    if (!$canFinish) {
        $response = new App\Http\Response($response->status, $response->body, $response->headers + [
            'Connection' => 'close',
            'Content-Length' => (string) strlen($response->body),
        ]);
    }
}
$response->send();

if ($installed && $app !== null) {
    try {
        if ($canFinish) {
            fastcgi_finish_request();
        } else {
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            flush();
        }
        $app->pseudoCron()->maybeRun($app->clock()->now());
    } catch (Throwable $e) {
        error_log('Pseudo-cron: ' . $e->getMessage());
    }
}

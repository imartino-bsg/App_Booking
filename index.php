<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli-server') {
    $p = parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (is_string($p) && str_starts_with($p, '/assets/') && is_file(__DIR__ . $p)) {
        return false;
    }
}

require __DIR__ . '/vendor/autoload.php';

$config = App\Config\InstallConfig::load(__DIR__ . '/data/config.php');
$app = new App\App($config, __DIR__);
$response = $app->handle(App\Http\Request::fromGlobals());

// Il visitatore deve avere la pagina subito: chiudiamo la connessione prima del pseudo-cron.
$canFinish = function_exists('fastcgi_finish_request');
if ($config->isInstalled()) {
    ignore_user_abort(true);
    if (!$canFinish) {
        $response = new App\Http\Response($response->status, $response->body, $response->headers + [
            'Connection' => 'close',
            'Content-Length' => (string) strlen($response->body),
        ]);
    }
}
// Libera il lock di sessione: la prossima richiesta dello stesso visitatore non aspetta il pseudo-cron.
$app->closeSession();
$response->send();

if ($config->isInstalled()) {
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

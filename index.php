<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli-server') {
    $p = parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (is_string($p) && str_starts_with($p, '/assets/') && is_file(__DIR__ . $p)) {
        return false;
    }
}

require __DIR__ . '/vendor/autoload.php';

// Task 3: la configurazione verrà caricata da data/config.php tramite InstallConfig.
$app = new App\App([]);
$app->handle(App\Http\Request::fromGlobals())->send();

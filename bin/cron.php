<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

// Percorso alternativo di config (sviluppo/test): primo argomento o variabile BOOKING_CONFIG.
$configPath = $argv[1] ?? getenv('BOOKING_CONFIG') ?: $root . '/data/config.php';
$sent = 0; // definito su ogni percorso, anche se il try cambia
try {
    $app = new App\App(App\Config\InstallConfig::load($configPath), $root);
    if (!$app->config()->isInstalled()) {
        fwrite(STDERR, "Applicazione non installata: nessun promemoria inviato.\n");
        exit(1);
    }
    $sent = $app->pseudoCron()->runNow($app->clock()->now());
    $app->afterResponse()->run(); // da CLI non c'è risposta da aspettare: eventuali email accodate partono subito
    if ($sent === null) {
        throw new RuntimeException('file di lock non utilizzabile');
    }
} catch (Throwable $e) {
    $message = 'Errore cron: ' . $e->getMessage();
    error_log($message);
    if ((string) ini_get('error_log') !== '') {
        fwrite(STDERR, $message . "\n"); // senza registro configurato error_log() scrive già su stderr
    }
    exit(1);
}
echo "Promemoria elaborati: {$sent}\n";

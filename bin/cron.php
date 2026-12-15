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
$app = new App\App(App\Config\InstallConfig::load($configPath), $root);
if (!$app->config()->isInstalled()) {
    fwrite(STDERR, "Applicazione non installata: nessun promemoria inviato.\n");
    exit(1);
}

try {
    $sent = $app->pseudoCron()->runNow($app->clock()->now());
    if ($sent === null) {
        throw new RuntimeException('file di lock non utilizzabile');
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Errore cron: ' . $e->getMessage() . "\n");
    exit(1);
}
echo "Promemoria elaborati: {$sent}\n";

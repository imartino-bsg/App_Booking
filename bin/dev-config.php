<?php

declare(strict_types=1);

/**
 * Sviluppo locale: scrive data/config.php per il database booking_dev (creato da bin/dev-db.sh).
 * Login Google finto, email salvate in data/mail/*.eml invece che inviate, branding di esempio.
 * Uso: php bin/dev-config.php   (sovrascrive la config esistente; i segreti restano quelli già generati)
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Config\InstallConfig;

$root = dirname(__DIR__);
$dataDir = $root . '/data';
$path = $dataDir . '/config.php';
if (!is_dir($dataDir) && !mkdir($dataDir, 0775, true) && !is_dir($dataDir)) {
    fwrite(STDERR, "Impossibile creare {$dataDir}\n");
    exit(1);
}

$user = getenv('DEV_DB_USER') ?: 'booking';
$pass = getenv('DEV_DB_PASS') ?: 'booking';
$name = getenv('DEV_DB_NAME') ?: 'booking_dev';
$previous = InstallConfig::load($path);

InstallConfig::write($path, [
    'db' => [
        'dsn' => "mysql:host=127.0.0.1;dbname={$name};charset=utf8mb4",
        'user' => $user,
        'pass' => $pass,
    ],
    'app' => [
        'env' => 'dev',
        'base_url' => 'http://127.0.0.1:8080',
        'timezone' => 'Europe/Rome',
        'secret' => (string) ($previous->get('app.secret') ?: bin2hex(random_bytes(32))),
    ],
    'branding' => [
        'salon_name' => 'Salone Giulia',
        'color_primary' => '#1f2937',
        'color_accent' => '#d4a373',
        'font' => 'moderno',
        'logo' => '',
    ],
    'smtp' => [
        'host' => 'file', // solo in sviluppo: le email finiscono in data/mail/*.eml
        'port' => 25,
        'secure' => '',
        'user' => '',
        'pass' => '',
        'from_email' => 'salone@example.test',
        'from_name' => 'Salone Giulia',
    ],
    'google' => [
        'client_id' => '',
        'client_secret' => '',
        'fake' => true, // login Google simulato: attivo solo con app.env = 'dev'
    ],
]);

echo "Scritto {$path} (database {$name}, email in data/mail/)\n";

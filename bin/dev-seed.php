<?php

declare(strict_types=1);

/**
 * Sviluppo locale: ricrea da zero il database di sviluppo con dati di esempio (account, orari, servizi,
 * operatori, testi della vetrina) e svuota data/mail/. Rilanciabile: ogni volta riparte da un database pulito.
 * Rifiuta di partire se data/config.php non è una config di sviluppo (app.env = 'dev') o se il database non si
 * chiama booking_… (cancella TUTTE le tabelle: mai su un database vero).
 * Uso: php bin/dev-config.php && php bin/dev-seed.php [percorso della config, per i test]
 */

require __DIR__ . '/../vendor/autoload.php';

use App\App;
use App\Catalog\Operator;
use App\Catalog\Service;
use App\Catalog\WeeklyRange;
use App\Config\InstallConfig;
use App\Db\Migrator;
use App\Security\Role;

$root = dirname(__DIR__);
$config = InstallConfig::load($argv[1] ?? $root . '/data/config.php');
if (!$config->isDev() || !$config->isInstalled()) {
    fwrite(STDERR, "dev-seed: serve una config di sviluppo (app.env = 'dev'): lancia prima php bin/dev-config.php\n");
    exit(1);
}
$dbName = preg_match('/(?:^|[:;])dbname=([^;]*)/', (string) $config->get('db.dsn'), $m) === 1 ? $m[1] : '';
if (!str_starts_with($dbName, 'booking_')) {
    fwrite(STDERR, "dev-seed: rifiuto di cancellare il database \"{$dbName}\": il nome deve iniziare con booking_ (es. booking_dev)\n");
    exit(1);
}

$app = new App($config, $root);
$db = $app->db();

// Database pulito: via tutte le tabelle, poi le migrazioni da capo.
$db->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach ($db->all('SHOW TABLES') as $row) {
    $db->exec('DROP TABLE `' . str_replace('`', '``', (string) array_values($row)[0]) . '`');
}
$db->exec('SET FOREIGN_KEY_CHECKS = 1');
(new Migrator($db, $root . '/migrations'))->migrate();

$auth = $app->adminAuth();
$auth->createUser('installer@example.test', 'password-dev-1', Role::Installer);
$auth->createUser('titolare@example.test', 'password-dev-1', Role::Owner);

// Orari: martedì–sabato 09:00–12:30 e 14:30–19:00 (weekday ISO, 1 = lunedì).
$hours = [];
foreach (range(2, 6) as $weekday) {
    $hours[] = new WeeklyRange($weekday, '09:00', '12:30');
    $hours[] = new WeeklyRange($weekday, '14:30', '19:00');
}
$app->schedule()->saveOpeningHours($hours);

$services = [];
foreach ([
    ['Donna', 'Taglio donna', 45, 2500],
    ['Uomo', 'Taglio uomo', 30, 1800],
    ['Donna', 'Piega', 30, 1800],
    ['Colore', 'Colore', 90, 5000],
    ['Colore', 'Meches', 120, 7000],
] as $i => [$category, $name, $minutes, $cents]) {
    $services[$name] = $app->services()->save(new Service(null, $category, $name, $minutes, $cents, true, $i + 1));
}

$operators = [
    'Giulia' => array_values($services),
    'Marco' => [$services['Taglio donna'], $services['Taglio uomo'], $services['Piega']],
];
$sort = 0;
foreach ($operators as $name => $serviceIds) {
    $id = $app->operators()->save(new Operator(null, $name, null, true, ++$sort, $serviceIds));
    $app->operators()->saveShifts($id, $hours);
}

foreach ([
    'salon_description' => "Salone Giulia è un salone di quartiere dal 2009: tagli, pieghe e colore su misura, con prodotti delicati e tanta attenzione ai dettagli.",
    'salon_address' => 'Via Roma 12, 20121 Milano',
    'salon_phone' => '02 1234567',
    'salon_whatsapp' => '333 765 4321',
    'salon_email' => 'salone@example.test',
    'instagram_url' => 'https://www.instagram.com/salonegiulia.example',
    'legal_name' => 'Salone Giulia di Giulia Verdi',
    'vat_number' => '01234567890',
] as $name => $value) {
    $app->settings()->set($name, $value);
}

foreach (glob($root . '/data/mail/*.eml') ?: [] as $file) {
    unlink($file);
}

echo "Dati di esempio pronti. Area riservata: titolare@example.test / installer@example.test, password password-dev-1\n";

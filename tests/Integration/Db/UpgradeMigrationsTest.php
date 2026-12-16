<?php

declare(strict_types=1);

namespace Tests\Integration\Db;

use App\Booking\AppointmentRepository;
use App\Config\InstallConfig;
use App\Config\Settings;
use App\Db\Database;
use App\Db\Migrator;
use App\Notify\EmailChannel;
use App\Notify\IcsGenerator;
use App\Notify\MessageFactory;
use App\Notify\NotificationLog;
use App\Notify\NotificationService;
use App\Notify\ReminderScheduler;
use App\View;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Tests\Support\ArrayMailer;
use Tests\Support\DbTestCase;
use Tests\Support\FixedClock;

/** Aggiornamento di un'installazione esistente: le migrazioni dopo la 001 applicate su dati già presenti. */
final class UpgradeMigrationsTest extends TestCase
{
    private const DB = 'booking_upgrade_test';
    private const MIGRATIONS = __DIR__ . '/../../../migrations';

    private Database $server;
    private Database $db;
    private string $dir;

    protected function setUp(): void
    {
        $user = DbTestCase::env('TEST_DB_USER', 'booking');
        $pass = DbTestCase::env('TEST_DB_PASS', 'booking');
        $this->server = Database::connect(DbTestCase::dsn(), $user, $pass);
        $this->server->exec('DROP DATABASE IF EXISTS `' . self::DB . '`');
        $this->server->exec('CREATE DATABASE `' . self::DB . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $this->db = Database::connect(DbTestCase::dsn(self::DB), $user, $pass);
        $this->dir = sys_get_temp_dir() . '/upgrade-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        $this->server->exec('DROP DATABASE IF EXISTS `' . self::DB . '`');
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    /** Porta l'installazione fino al file indicato (incluso), come un aggiornamento caricato via FTP. */
    private function migrateUpTo(string $last): array
    {
        foreach (glob(self::MIGRATIONS . '/*.sql') ?: [] as $file) {
            if (basename($file) <= $last) {
                copy($file, $this->dir . '/' . basename($file));
            }
        }

        return (new Migrator($this->db, $this->dir))->migrate();
    }

    private function appointment(string $start, string $created = '2026-12-01 09:00:00', ?string $phone = null): int
    {
        $op = (int) ($this->db->value('SELECT id FROM operators LIMIT 1') ?? $this->db->insert('operators', ['name' => 'Giulia']));

        return $this->db->insert('appointments', [
            'operator_id' => $op, 'customer_name' => 'Anna', 'customer_email' => 'anna@example.com', 'customer_phone' => $phone,
            'start_at' => $start, 'end_at' => (new DateTimeImmutable($start))->modify('+45 minutes')->format('Y-m-d H:i:s'),
            'source' => 'web', 'status' => 'confirmed', 'send_emails' => 1, 'created_at' => $created,
        ]);
    }

    public function test_reminder_sent_before_the_upgrade_is_not_sent_again(): void
    {
        $this->migrateUpTo('001_schema.sql');
        $id = $this->appointment('2026-12-17 09:00:00');
        // Riga scritta dal codice di prima: nessuna colonna ref.
        $this->db->exec(
            "INSERT INTO notification_log (appointment_id, kind, channel, status, error, created_at)
             VALUES (?, 'reminder', 'email', 'sent', NULL, '2026-12-16 09:05:00')",
            [$id]
        );

        $this->migrateUpTo('999');

        $cfg = sys_get_temp_dir() . '/upg_' . bin2hex(random_bytes(4)) . '.php';
        InstallConfig::write($cfg, ['app' => ['base_url' => 'https://salone.test', 'timezone' => 'Europe/Rome'], 'branding' => ['salon_name' => 'S']]);
        try {
            $settings = new Settings($this->db);
            $mailer = new ArrayMailer();
            $clock = new FixedClock('2026-12-16 10:00');
            $notifier = new NotificationService(
                [new EmailChannel($mailer)],
                new MessageFactory(new View(__DIR__ . '/../../../templates'), InstallConfig::load($cfg), $settings, new IcsGenerator(), $clock),
                new NotificationLog($this->db, $clock),
            );
            (new ReminderScheduler(new AppointmentRepository($this->db), $notifier, $settings))
                ->run(new DateTimeImmutable('2026-12-16 10:00', new DateTimeZone('Europe/Rome')));
        } finally {
            unlink($cfg);
        }

        $this->assertSame([], $mailer->sent, 'promemoria già inviato prima dell\'aggiornamento');
        $this->assertSame('2026-12-17 09:00', $this->db->value("SELECT ref FROM notification_log WHERE kind = 'reminder'"));
    }

    public function test_002_can_be_run_again_after_a_partial_failure(): void
    {
        $this->migrateUpTo('001_schema.sql');
        // Interruzione a metà: la prima ALTER è passata, la registrazione in schema_migrations no.
        $this->db->exec('ALTER TABLE appointments ADD COLUMN rescheduled_at DATETIME NULL AFTER created_at');

        $this->assertContains('002_promemoria.sql', $this->migrateUpTo('002_promemoria.sql'));

        // E una seconda esecuzione completa non rompe nulla.
        $this->db->exec("DELETE FROM schema_migrations WHERE version = '002_promemoria.sql'");
        $this->assertSame(['002_promemoria.sql'], $this->migrateUpTo('002_promemoria.sql'));
        $this->assertSame(1, (int) $this->db->value(
            "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notification_log' AND COLUMN_NAME = 'ref'"
        ));
        $this->assertSame(
            ['appointment_id', 'kind', 'channel', 'status', 'ref'],
            array_column($this->db->all(
                "SELECT COLUMN_NAME AS c FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notification_log' AND INDEX_NAME = 'uq_notification' ORDER BY SEQ_IN_INDEX"
            ), 'c')
        );
    }

    public function test_002_backfill_does_not_stop_on_duplicates_when_run_again(): void
    {
        // Prima esecuzione interrotta dopo le ALTER: l'app ha già scritto un promemoria con ref accanto a quello
        // vecchio senza ref. Il backfill darebbe a entrambi la stessa chiave (errore 1062).
        $this->migrateUpTo('002_promemoria.sql');
        $id = $this->appointment('2026-12-17 09:00:00');
        foreach (['', '2026-12-17 09:00'] as $ref) {
            $this->db->exec(
                "INSERT INTO notification_log (appointment_id, kind, channel, status, ref, error, created_at)
                 VALUES (?, 'reminder', 'email', 'sent', ?, NULL, '2026-12-16 09:05:00')",
                [$id, $ref]
            );
        }
        $this->db->exec("DELETE FROM schema_migrations WHERE version = '002_promemoria.sql'");

        $this->assertSame(['002_promemoria.sql'], $this->migrateUpTo('002_promemoria.sql'));
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM notification_log WHERE ref = '2026-12-17 09:00'"));
    }

    public function test_005_adds_deletion_request_column_and_can_be_run_again(): void
    {
        $this->migrateUpTo('004_telefoni.sql');
        $this->db->insert('customers', ['name' => 'Anna', 'phone' => '+393331234567', 'created_at' => '2026-12-01 09:00:00']);

        $this->assertSame(['005_richiesta_cancellazione.sql'], $this->migrateUpTo('005_richiesta_cancellazione.sql'));
        $this->db->exec("DELETE FROM schema_migrations WHERE version = '005_richiesta_cancellazione.sql'");
        $this->assertSame(['005_richiesta_cancellazione.sql'], $this->migrateUpTo('005_richiesta_cancellazione.sql'));

        $this->assertNull($this->db->value('SELECT deletion_requested_at FROM customers'));
        $this->assertSame('YES', $this->db->value(
            "SELECT IS_NULLABLE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers' AND COLUMN_NAME = 'deletion_requested_at'"
        ));
    }

    /**
     * Prima della correzione del Task B4, "39 333 1234567" scritto senza + diventava +39393331234567. La 004 corregge
     * solo i valori che, tolto il 39 in più, sono un cellulare italiano plausibile (+39 3…, 9–10 cifre dopo il 39);
     * non unisce clienti: due schede con lo stesso numero restano due (vale la più vecchia, findByPhone).
     */
    public function test_004_fixes_phones_saved_with_a_doubled_39_and_merges_nothing(): void
    {
        $this->migrateUpTo('003_invii_in_corso.sql');
        $customer = fn (string $name, ?string $phone): int => $this->db->insert('customers', ['name' => $name, 'phone' => $phone, 'created_at' => '2026-12-01 09:00:00']);
        $anna = $customer('Anna', '+393331234567');           // già corretto
        $doppio = $customer('Anna bis', '+39393331234567');   // vecchia regola: 39 raddoppiato (cellulare di 10 cifre)
        $nove = $customer('Bea', '+3939333123456');           // 39 raddoppiato, cellulare di 9 cifre
        $cell393 = $customer('Carla', '+393931234567');       // cellulare nazionale 393 1234567: resta
        $fisso = $customer('Dora', '+39390212345678');        // non è un cellulare: resta
        $estero = $customer('Eva', '+41791234567');
        $niente = $customer('Fede', null);
        $appt = $this->appointment('2026-12-17 09:00:00', phone: '+39393331234567');

        $this->migrateUpTo('004_telefoni.sql');

        $phones = array_column($this->db->all('SELECT id, phone FROM customers ORDER BY id'), 'phone', 'id');
        $this->assertSame([
            $anna => '+393331234567',
            $doppio => '+393331234567',
            $nove => '+39333123456',
            $cell393 => '+393931234567',
            $fisso => '+39390212345678',
            $estero => '+41791234567',
            $niente => null,
        ], $phones);
        $this->assertSame(7, (int) $this->db->value('SELECT COUNT(*) FROM customers'), 'nessuna unione automatica');
        $this->assertSame('+393331234567', $this->db->value('SELECT customer_phone FROM appointments WHERE id = ?', [$appt]));
    }
}

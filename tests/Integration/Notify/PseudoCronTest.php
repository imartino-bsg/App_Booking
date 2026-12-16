<?php

declare(strict_types=1);

namespace Tests\Integration\Notify;

use App\Booking\AppointmentRepository;
use App\Config\Settings;
use App\Notify\PseudoCron;
use App\Notify\ReminderScheduler;
use DateTimeImmutable;
use DateTimeZone;
use Tests\Support\DbTestCase;
use Tests\Support\SpyNotifier;

final class PseudoCronTest extends DbTestCase
{
    private Settings $settings;
    private PseudoCron $cron;
    private string $lock;
    private SpyNotifier $spy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = new Settings(self::$db);
        $this->lock = sys_get_temp_dir() . '/cron_' . bin2hex(random_bytes(5)) . '.lock';
        $this->spy = new SpyNotifier();
        $scheduler = new ReminderScheduler(new AppointmentRepository(self::$db), $this->spy, $this->settings);
        $this->cron = new PseudoCron($scheduler, $this->settings, $this->lock);
    }

    protected function tearDown(): void
    {
        @unlink($this->lock);
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-16 10:00:00', new DateTimeZone('Europe/Rome'));
    }

    public function test_pseudo_cron_skips_within_interval(): void
    {
        $this->settings->set('cron_last_run', (string) ($this->now()->getTimestamp() - 60));

        $this->assertFalse($this->cron->maybeRun($this->now()));
        $this->assertSame((string) ($this->now()->getTimestamp() - 60), $this->settings->get('cron_last_run'));
    }

    public function test_pseudo_cron_skips_when_lock_is_held(): void
    {
        $h = fopen($this->lock, 'c');
        flock($h, LOCK_EX);
        try {
            $this->assertFalse($this->cron->maybeRun($this->now()));
            $this->assertSame('', $this->settings->get('cron_last_run'));
        } finally {
            fclose($h);
        }
    }

    public function test_pseudo_cron_runs_and_records_time(): void
    {
        $this->assertTrue($this->cron->maybeRun($this->now()));
        $this->assertSame((string) $this->now()->getTimestamp(), $this->settings->get('cron_last_run'));
        $this->assertFalse($this->cron->maybeRun($this->now()->modify('+60 seconds')));
        $this->assertTrue($this->cron->maybeRun($this->now()->modify('+301 seconds')));
    }

    public function test_recheck_inside_lock_sees_a_run_finished_by_another_request(): void
    {
        $this->assertSame('', $this->settings->get('cron_last_run')); // letto (e messo in cache) prima del lock
        (new Settings(self::$db))->set('cron_last_run', (string) ($this->now()->getTimestamp() - 10)); // l'altra richiesta

        $this->assertFalse($this->cron->maybeRun($this->now()));
        $this->assertSame((string) ($this->now()->getTimestamp() - 10), $this->settings->fresh('cron_last_run'));
    }

    public function test_lock_is_released_after_run(): void
    {
        $this->cron->maybeRun($this->now());
        $h = fopen($this->lock, 'c');
        $this->assertTrue(flock($h, LOCK_EX | LOCK_NB));
        fclose($h);
    }

    public function test_run_now_records_time_and_makes_pseudo_cron_back_off(): void
    {
        $this->assertSame(0, $this->cron->runNow($this->now()));
        $this->assertSame((string) $this->now()->getTimestamp(), $this->settings->get('cron_last_run'));
        $this->assertFalse($this->cron->maybeRun($this->now()->modify('+60 seconds')));
    }

    /** Appuntamento con promemoria dovuto alle 10:00 del 16/12 (inizia il 17 alle 09:00, preso il 10/12). */
    private function dueAppointment(): int
    {
        $operator = self::$db->insert('operators', ['name' => 'Giulia']);

        return (new AppointmentRepository(self::$db))->insert([
            'operator_id' => $operator, 'customer_name' => 'Anna', 'customer_email' => 'anna@example.com',
            'start_at' => '2026-12-17 09:00:00', 'end_at' => '2026-12-17 09:45:00', 'source' => 'web',
            'status' => 'confirmed', 'send_emails' => 1, 'created_at' => '2026-12-10 09:00:00',
        ], []);
    }

    public function test_maybe_run_when_due_really_runs_the_scheduler(): void
    {
        $id = $this->dueAppointment();
        $this->settings->set('cron_last_run', (string) ($this->now()->getTimestamp() - 301));

        $this->assertTrue($this->cron->maybeRun($this->now()));
        $this->assertSame([\App\Notify\Kind::Reminder], $this->spy->kinds());
        $this->assertSame($id, $this->spy->calls[0][1]->id);
    }

    public function test_maybe_run_does_not_run_the_scheduler_when_not_due_or_already_done_by_another_request(): void
    {
        $this->dueAppointment();
        $this->settings->set('cron_last_run', (string) ($this->now()->getTimestamp() - 60));
        $this->assertFalse($this->cron->maybeRun($this->now()));

        // Fuori dal lock sembra dovuto (valore in cache), dentro il lock il valore riletto dice di no.
        $cron = new PseudoCron(new ReminderScheduler(new AppointmentRepository(self::$db), $this->spy, $settings = new Settings(self::$db)), $settings, $this->lock);
        $settings->get('cron_last_run');
        self::$db->exec("UPDATE settings SET value = ? WHERE name = 'cron_last_run'", [(string) ($this->now()->getTimestamp() + 400)]);
        $this->assertFalse($cron->maybeRun($this->now()->modify('+400 seconds')));

        $this->assertSame([], $this->spy->calls);
    }

    public function test_housekeeping_runs_inside_the_lock_and_a_failure_does_not_stop_the_run(): void
    {
        $calls = [];
        $scheduler = new ReminderScheduler(new AppointmentRepository(self::$db), $this->spy, $this->settings);
        $cron = new PseudoCron($scheduler, $this->settings, $this->lock, 300, [
            static function (DateTimeImmutable $now): void {
                throw new \RuntimeException('pulizia fallita');
            },
            function (DateTimeImmutable $now) use (&$calls): void {
                $calls[] = $now->format('Y-m-d H:i');
                // dentro il lock: un'altra esecuzione non parte
                $this->assertFalse(flock($h = fopen($this->lock, 'c'), LOCK_EX | LOCK_NB));
                fclose($h);
            },
        ]);
        $old = ini_set('error_log', '/dev/null');
        try {
            $this->assertSame(0, $cron->runNow($this->now()));
        } finally {
            ini_set('error_log', (string) $old);
        }
        $this->assertSame(['2026-12-16 10:00'], $calls);
    }

    public function test_housekeeping_runs_even_when_the_reminders_fail(): void
    {
        $this->dueAppointment();
        $failing = new class implements \App\Notify\Notifier {
            public function notify(\App\Notify\Kind $kind, \App\Booking\Appointment $a): void
            {
                throw new \RuntimeException('smtp giù');
            }
        };
        $calls = 0;
        $cron = new PseudoCron(new ReminderScheduler(new AppointmentRepository(self::$db), $failing, $this->settings), $this->settings, $this->lock, 300, [
            static function () use (&$calls): void {
                $calls++;
            },
        ]);
        try {
            $cron->runNow($this->now());
            $this->fail('l\'errore dei promemoria resta visibile');
        } catch (\RuntimeException $e) {
            $this->assertSame('smtp giù', $e->getMessage());
        }
        $this->assertSame(1, $calls);
        $h = fopen($this->lock, 'c');
        $this->assertTrue(flock($h, LOCK_EX | LOCK_NB), 'lock rilasciato');
        fclose($h);
    }
}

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

    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = new Settings(self::$db);
        $this->lock = sys_get_temp_dir() . '/cron_' . bin2hex(random_bytes(5)) . '.lock';
        $scheduler = new ReminderScheduler(new AppointmentRepository(self::$db), new SpyNotifier(), $this->settings);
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
}

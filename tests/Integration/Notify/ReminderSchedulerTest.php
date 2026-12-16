<?php

declare(strict_types=1);

namespace Tests\Integration\Notify;

use App\Booking\AppointmentRepository;
use App\Config\InstallConfig;
use App\Config\Settings;
use App\Notify\EmailChannel;
use App\Notify\IcsGenerator;
use App\Notify\MessageFactory;
use App\Notify\NotificationLog;
use App\Notify\NotificationService;
use App\Notify\ReminderScheduler;
use App\View;
use DateTimeImmutable;
use DateTimeZone;
use Tests\Support\ArrayMailer;
use Tests\Support\DbTestCase;
use Tests\Support\FixedClock;

final class ReminderSchedulerTest extends DbTestCase
{
    private ArrayMailer $mailer;
    private ReminderScheduler $scheduler;
    private AppointmentRepository $appointments;
    private string $cfgPath;
    private int $operatorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cfgPath = sys_get_temp_dir() . '/rcfg_' . bin2hex(random_bytes(5)) . '.php';
        InstallConfig::write($this->cfgPath, [
            'app' => ['base_url' => 'https://salonegiulia.it', 'timezone' => 'Europe/Rome'],
            'branding' => ['salon_name' => 'Salone Giulia'],
            'smtp' => ['from_email' => 'noreply@salonegiulia.it', 'from_name' => 'Salone Giulia'],
        ]);
        $settings = new Settings(self::$db);
        $this->mailer = new ArrayMailer();
        $factory = new MessageFactory(
            new View(__DIR__ . '/../../../templates'),
            InstallConfig::load($this->cfgPath),
            $settings,
            new IcsGenerator(),
            new FixedClock('2026-12-16 10:00')
        );
        $notifier = new NotificationService([new EmailChannel($this->mailer)], $factory, new NotificationLog(self::$db, new FixedClock('2026-12-15 18:00')));
        $this->appointments = new AppointmentRepository(self::$db);
        $this->scheduler = new ReminderScheduler($this->appointments, $notifier, $settings);
        $this->operatorId = self::$db->insert('operators', ['name' => 'Giulia']);
    }

    protected function tearDown(): void
    {
        @unlink($this->cfgPath);
    }

    private function book(string $start, string $status = 'confirmed', int $sendEmails = 1, ?string $email = 'anna@example.com', string $createdAt = '2026-12-10 09:00:00'): int
    {
        $end = (new DateTimeImmutable($start))->modify('+45 minutes')->format('Y-m-d H:i:s');

        return $this->appointments->insert([
            'operator_id' => $this->operatorId,
            'customer_name' => 'Anna Rossi',
            'customer_email' => $email,
            'start_at' => $start,
            'end_at' => $end,
            'source' => 'web',
            'status' => $status,
            'send_emails' => $sendEmails,
            'created_at' => $createdAt,
        ], [['service_id' => null, 'name' => 'Taglio', 'duration_min' => 45, 'price_from_cents' => null]]);
    }

    private function now(string $at = '2026-12-16 10:00'): DateTimeImmutable
    {
        return new DateTimeImmutable($at, new DateTimeZone('Europe/Rome'));
    }

    /** Spostamento fatto dal salone: nuovo orario e momento dello spostamento (come BookingService::updateBySalon). */
    private function move(int $id, string $start, string $at): void
    {
        self::$db->update('appointments', [
            'start_at' => $start,
            'end_at' => (new DateTimeImmutable($start))->modify('+45 minutes')->format('Y-m-d H:i:s'),
            'rescheduled_at' => $at,
        ], ['id' => $id]);
    }

    public function test_sends_reminder_for_appointment_within_window(): void
    {
        $this->book('2026-12-17 09:00:00');

        $this->assertSame(1, $this->scheduler->run($this->now()));
        $this->assertCount(1, $this->mailer->sent);
        $this->assertSame('anna@example.com', $this->mailer->sent[0]['to']);
    }

    public function test_skips_outside_window_cancelled_and_opted_out(): void
    {
        $this->book('2026-12-17 11:00:00');                       // 25 ore: fuori finestra
        $this->book('2026-12-17 08:00:00', 'cancelled');          // annullato
        $this->book('2026-12-17 08:30:00', 'confirmed', 0);       // senza email
        $this->book('2026-12-17 08:45:00', 'confirmed', 1, null); // senza indirizzo
        $this->book('2026-12-16 09:00:00');                       // gia' iniziato

        $this->assertSame(0, $this->scheduler->run($this->now()));
        $this->assertCount(0, $this->mailer->sent);
    }

    public function test_second_run_sends_nothing_new(): void
    {
        $this->book('2026-12-17 09:00:00');

        $this->scheduler->run($this->now());
        $this->scheduler->run($this->now());

        $this->assertCount(1, $this->mailer->sent);
    }

    public function test_no_reminder_for_booking_created_inside_the_window(): void
    {
        // U3: prenotato meno di 24 ore prima → basta la conferma.
        $this->book('2026-12-17 09:00:00', createdAt: '2026-12-16 09:30:00');
        $this->assertSame(0, $this->scheduler->run($this->now()));
        $this->assertCount(0, $this->mailer->sent);
    }

    public function test_reminder_for_booking_created_exactly_reminder_hours_before(): void
    {
        $this->book('2026-12-17 09:00:00', createdAt: '2026-12-16 09:00:00');
        $this->assertSame(1, $this->scheduler->run($this->now()));
    }

    public function test_reminder_is_rearmed_when_the_salon_moves_the_appointment(): void
    {
        $id = $this->book('2026-12-17 09:00:00');
        $this->scheduler->run($this->now());
        $this->assertCount(1, $this->mailer->sent);

        $this->move($id, '2026-12-18 09:00:00', '2026-12-16 10:30:00');
        $this->scheduler->run($this->now('2026-12-16 11:00'));
        $this->assertCount(1, $this->mailer->sent, 'il nuovo orario non è ancora nella finestra');

        $this->scheduler->run($this->now('2026-12-17 09:30'));
        $this->scheduler->run($this->now('2026-12-17 10:00'));
        $this->assertCount(2, $this->mailer->sent, 'un promemoria per il nuovo orario, uno solo');
        $this->assertStringContainsString('venerdì 18 dicembre 2026', $this->mailer->sent[1]['text']);
    }

    public function test_no_reminder_when_moved_to_a_time_inside_the_window(): void
    {
        $id = $this->book('2026-12-20 09:00:00');
        $this->move($id, '2026-12-17 09:00:00', '2026-12-16 10:00:00');
        $this->assertSame(0, $this->scheduler->run($this->now('2026-12-16 10:05')));
        $this->assertCount(0, $this->mailer->sent);
    }
}

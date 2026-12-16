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

    private function book(string $start, string $status = 'confirmed', int $sendEmails = 1, ?string $email = 'anna@example.com'): int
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
            'created_at' => '2026-12-10 09:00:00',
        ], [['service_id' => null, 'name' => 'Taglio', 'duration_min' => 45, 'price_from_cents' => null]]);
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-16 10:00', new DateTimeZone('Europe/Rome'));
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
}

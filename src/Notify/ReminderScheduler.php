<?php

declare(strict_types=1);

namespace App\Notify;

use App\Booking\AppointmentRepository;
use App\Config\Settings;
use DateTimeImmutable;

final class ReminderScheduler
{
    public function __construct(
        private readonly AppointmentRepository $appointments,
        private readonly Notifier $notifier,
        private readonly Settings $settings,
    ) {
    }

    /** Passa al notificatore i promemoria dovuti; la deduplica e' di NotificationService. Restituisce quanti ne ha passati. */
    public function run(DateTimeImmutable $now): int
    {
        $to = $now->modify('+' . max(0, $this->settings->int('reminder_hours')) . ' hours');
        $passed = 0;
        foreach ($this->appointments->dueForReminder($now, $to) as $a) {
            if (!$a->sendEmails || $a->customerEmail === null || trim($a->customerEmail) === '') {
                continue;
            }
            $this->notifier->notify(Kind::Reminder, $a);
            $passed++;
        }

        return $passed;
    }
}

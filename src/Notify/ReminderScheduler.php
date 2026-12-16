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

    /**
     * Passa al notificatore i promemoria dovuti; la deduplica (per appuntamento e orario) e' di NotificationService.
     * Restituisce quanti ne ha passati.
     *
     * U3: niente promemoria se l'appuntamento e' stato preso (o spostato dal salone) quando mancavano meno di
     * reminder_hours all'inizio: basta la conferma (o l'avviso di modifica).
     */
    public function run(DateTimeImmutable $now): int
    {
        $hours = max(0, $this->settings->int('reminder_hours'));
        $to = $now->modify('+' . $hours . ' hours');
        $passed = 0;
        foreach ($this->appointments->dueForReminder($now, $to) as $a) {
            if (!$a->sendEmails || $a->customerEmail === null || trim($a->customerEmail) === '') {
                continue;
            }
            $armedAt = $a->rescheduledAt ?? $a->createdAt;
            if ($armedAt !== null && $armedAt->modify('+' . $hours . ' hours') > $a->start) {
                continue;
            }
            $this->notifier->notify(Kind::Reminder, $a);
            $passed++;
        }

        return $passed;
    }
}

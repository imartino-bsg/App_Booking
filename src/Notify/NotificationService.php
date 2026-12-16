<?php

declare(strict_types=1);

namespace App\Notify;

use App\Booking\Appointment;
use Throwable;

final class NotificationService implements Notifier
{
    /** Tipi che possono ripetersi per lo stesso appuntamento (il salone sposta l'appuntamento piu' volte). */
    private const REPEATABLE = [Kind::ChangedBySalon];

    /** @param list<NotificationChannel> $channels */
    public function __construct(
        private readonly array $channels,
        private readonly MessageFactory $factory,
        private readonly NotificationLog $log,
    ) {
    }

    public function notify(Kind $kind, Appointment $a): void
    {
        try {
            $messages = array_filter([
                $this->factory->forCustomer($kind, $a),
                $this->factory->forSalon($kind, $a),
            ]);
        } catch (Throwable) {
            return; // un errore di composizione non deve mai far fallire la prenotazione
        }
        foreach ($messages as $message) {
            foreach ($this->channels as $channel) {
                $this->deliver($channel, $message, $kind, $a);
            }
        }
    }

    private function deliver(NotificationChannel $channel, Message $message, Kind $kind, Appointment $a): void
    {
        try {
            if (!$channel->canSend($message->to)) {
                error_log(sprintf(
                    'Notifica %s per l\'appuntamento %d non inviata: destinatario senza recapito per il canale %s.',
                    $kind->value,
                    $a->id,
                    $channel->name()
                ));

                return;
            }
            $dedupe = !in_array($kind, self::REPEATABLE, true);
            // Il promemoria è legato all'orario: se il salone sposta l'appuntamento, ne parte uno per il nuovo orario (U3).
            $ref = $kind === Kind::Reminder ? $a->start->format('Y-m-d H:i') : '';
            if ($dedupe && $this->log->alreadySent($a->id, $kind, $channel->name(), $ref)) {
                return;
            }
            try {
                $channel->send($message);
            } catch (Throwable $e) {
                $this->log->record($a->id, $kind, $channel->name(), 'failed', $e->getMessage(), $ref);
                return;
            }
            $this->log->record($a->id, $kind, $channel->name(), 'sent', null, $ref);
        } catch (Throwable) {
            // anche un errore del log non deve risalire
        }
    }
}

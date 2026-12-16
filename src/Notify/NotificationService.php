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
        } catch (Throwable $e) {
            $this->report($kind, $a, 'composizione', $e); // un errore di composizione non deve mai far fallire la prenotazione

            return;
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
            // Traccia dell'invio in corso: se il processo muore qui (limite di tempo), la riga 'pending' resta visibile.
            $this->log->record($a->id, $kind, $channel->name(), 'pending', null, $ref);
            try {
                $channel->send($message);
            } catch (Throwable $e) {
                $this->log->record($a->id, $kind, $channel->name(), 'failed', $e->getMessage(), $ref);
                $this->log->clearPending($a->id, $kind, $channel->name(), $ref);
                return;
            }
            $this->log->record($a->id, $kind, $channel->name(), 'sent', null, $ref);
            $this->log->clearPending($a->id, $kind, $channel->name(), $ref);
        } catch (Throwable $e) {
            // anche un errore del log (es. migrazione non applicata) non deve risalire, ma deve vedersi
            $this->report($kind, $a, $channel->name(), $e);
        }
    }

    /** Una riga nel registro di PHP: classe e messaggio ripulito (niente stack trace né credenziali). */
    private function report(Kind $kind, Appointment $a, string $where, Throwable $e): void
    {
        error_log(sprintf(
            'Notifica %s per l\'appuntamento %d (%s) non riuscita: %s: %s',
            $kind->value,
            $a->id,
            $where,
            get_class($e),
            $this->log->clean($e->getMessage())
        ));
    }
}

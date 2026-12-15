<?php

declare(strict_types=1);

namespace App\Notify;

use App\Db\Database;
use DateTimeImmutable;

final class NotificationLog
{
    public function __construct(private readonly Database $db)
    {
    }

    public function alreadySent(int $appointmentId, Kind $k, string $channel): bool
    {
        return $this->db->value(
            "SELECT 1 FROM notification_log WHERE appointment_id = ? AND kind = ? AND channel = ? AND status = 'sent' LIMIT 1",
            [$appointmentId, $k->value, $channel]
        ) !== null;
    }

    /** Idempotente sulla chiave (appuntamento, tipo, canale, stato): una ripetizione aggiorna data ed errore. */
    public function record(int $appointmentId, Kind $k, string $channel, string $status, ?string $error): void
    {
        $this->db->exec(
            'INSERT INTO notification_log (appointment_id, kind, channel, status, error, created_at) VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE created_at = VALUES(created_at), error = VALUES(error)',
            [$appointmentId, $k->value, $channel, $status, $error, (new DateTimeImmutable())->format('Y-m-d H:i:s')]
        );
    }
}

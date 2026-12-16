<?php

declare(strict_types=1);

namespace App\Notify;

use App\Clock;
use App\Db\Database;

final class NotificationLog
{
    private const MAX_ERROR = 255;

    /** @var list<string> forme da mascherare, dalle più lunghe */
    private readonly array $secrets;

    /** Utente e password SMTP non finiscono mai negli errori salvati, né in chiaro né nelle forme codificate. */
    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        string $smtpUser = '',
        #[\SensitiveParameter] string $smtpPass = '',
    ) {
        $forms = [];
        foreach ([$smtpUser, $smtpPass] as $secret) {
            if ($secret !== '') {
                // in chiaro, AUTH LOGIN (base64) e nelle URL (percent-encoding)
                array_push($forms, $secret, base64_encode($secret), rawurlencode($secret), urlencode($secret));
            }
        }
        if ($smtpUser !== '' || $smtpPass !== '') {
            // AUTH PLAIN: base64 di "\0utente\0password"
            $forms[] = base64_encode("\0" . $smtpUser . "\0" . $smtpPass);
        }
        $forms = array_values(array_unique($forms));
        usort($forms, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $this->secrets = $forms;
    }

    /** $ref distingue invii dello stesso tipo per lo stesso appuntamento (il promemoria: l'orario di inizio). */
    public function alreadySent(int $appointmentId, Kind $k, string $channel, string $ref = ''): bool
    {
        return $this->db->value(
            "SELECT 1 FROM notification_log WHERE appointment_id = ? AND kind = ? AND channel = ? AND ref = ? AND status = 'sent' LIMIT 1",
            [$appointmentId, $k->value, $channel, $ref]
        ) !== null;
    }

    /** Idempotente sulla chiave (appuntamento, tipo, canale, stato, ref): una ripetizione aggiorna data ed errore. */
    public function record(int $appointmentId, Kind $k, string $channel, string $status, ?string $error, string $ref = ''): void
    {
        $this->db->exec(
            'INSERT INTO notification_log (appointment_id, kind, channel, ref, status, error, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE created_at = VALUES(created_at), error = VALUES(error)',
            [$appointmentId, $k->value, $channel, $ref, $status, $error === null ? null : $this->clean($error), $this->clock->now()->format('Y-m-d H:i:s')]
        );
    }

    /** Errore su una riga, al massimo 255 caratteri, senza credenziali (anche per il registro di PHP). */
    public function clean(string $error): string
    {
        foreach ($this->secrets as $secret) {
            if ($secret !== '') {
                $error = str_replace($secret, '***', $error);
            }
        }
        $error = trim((string) preg_replace('/\s+/u', ' ', $error));
        if (!mb_check_encoding($error, 'UTF-8')) {
            $error = mb_convert_encoding($error, 'UTF-8', 'UTF-8');
        }

        return mb_substr($error, 0, self::MAX_ERROR);
    }
}

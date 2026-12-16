<?php

declare(strict_types=1);

namespace App\Notify;

use App\Config\Settings;
use DateTimeImmutable;
use Throwable;

/** Cron "a richiesta" per gli hosting senza cron: al massimo una esecuzione ogni $intervalSeconds. */
final class PseudoCron
{
    public function __construct(
        private readonly ReminderScheduler $scheduler,
        private readonly Settings $settings,
        private readonly string $lockFile,
        private readonly int $intervalSeconds = 300,
        /** @var list<callable(DateTimeImmutable):void> pulizie eseguite dopo i promemoria, dentro il lock */
        private readonly array $housekeeping = [],
    ) {
    }

    /**
     * Il lock resta preso per tutta l'esecuzione: la deduplica dei promemoria non e' atomica,
     * il lock e' cio' che impedisce l'invio doppio con visite simultanee.
     */
    public function maybeRun(DateTimeImmutable $now): bool
    {
        if ($this->isRecent($now)) {
            return false;
        }

        // seconda verifica dentro il lock, sul valore riletto dal database: un'altra richiesta puo' essere appena finita
        return $this->locked(false, $now, fn () => !$this->isRecent($now, true)) !== null;
    }

    /**
     * Per il cron vero: attende (lock bloccante) un'esecuzione in corso, poi esegue sempre.
     * Restituisce quanti promemoria ha elaborato, null se il file di lock non e' utilizzabile.
     */
    public function runNow(DateTimeImmutable $now): ?int
    {
        return $this->locked(true, $now, static fn () => true);
    }

    /** @param callable():bool $proceed valutata a lock preso */
    private function locked(bool $blocking, DateTimeImmutable $now, callable $proceed): ?int
    {
        $handle = @fopen($this->lockFile, 'c');
        if ($handle === false) {
            return null;
        }
        try {
            if (!flock($handle, $blocking ? LOCK_EX : LOCK_EX | LOCK_NB)) {
                return null;
            }
            try {
                if (!$proceed()) {
                    return null;
                }
                $this->settings->set('cron_last_run', (string) $now->getTimestamp());
                try {
                    return $this->scheduler->run($now);
                } finally {
                    // Le pulizie non dipendono dai promemoria: girano anche se l'invio è fallito (l'errore resta).
                    $this->housekeep($now);
                }
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }

    private function housekeep(DateTimeImmutable $now): void
    {
        foreach ($this->housekeeping as $task) {
            try {
                $task($now);
            } catch (Throwable $e) {
                error_log('Pulizia del cron: ' . get_class($e) . ': ' . $e->getMessage());
            }
        }
    }

    private function isRecent(DateTimeImmutable $now, bool $fresh = false): bool
    {
        $last = (int) ($fresh ? $this->settings->fresh('cron_last_run') : $this->settings->get('cron_last_run'));

        return $last > 0 && $now->getTimestamp() - $last < $this->intervalSeconds;
    }
}

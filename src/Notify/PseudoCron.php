<?php

declare(strict_types=1);

namespace App\Notify;

use App\Config\Settings;
use DateTimeImmutable;

/** Cron "a richiesta" per gli hosting senza cron: al massimo una esecuzione ogni $intervalSeconds. */
final class PseudoCron
{
    public function __construct(
        private readonly ReminderScheduler $scheduler,
        private readonly Settings $settings,
        private readonly string $lockFile,
        private readonly int $intervalSeconds = 300,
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
        $handle = @fopen($this->lockFile, 'c');
        if ($handle === false) {
            return false;
        }
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                return false;
            }
            try {
                if ($this->isRecent($now)) { // un'altra richiesta e' appena finita
                    return false;
                }
                $this->settings->set('cron_last_run', (string) $now->getTimestamp());
                $this->scheduler->run($now);

                return true;
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }

    private function isRecent(DateTimeImmutable $now): bool
    {
        $last = (int) $this->settings->get('cron_last_run');

        return $last > 0 && $now->getTimestamp() - $last < $this->intervalSeconds;
    }
}

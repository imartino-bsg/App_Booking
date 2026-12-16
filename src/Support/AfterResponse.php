<?php

declare(strict_types=1);

namespace App\Support;

use Throwable;

/**
 * Lavoro da fare dopo aver inviato la risposta (le email della richiesta): index.php svuota la coda dopo
 * fastcgi_/litespeed_finish_request, prima del pseudo-cron; in CLI e nei test la si svuota esplicitamente.
 * Un compito che fallisce viene registrato con error_log e non ferma gli altri.
 */
final class AfterResponse
{
    /** @var list<callable():void> */
    private array $tasks = [];

    /** @param callable():void $task */
    public function defer(callable $task): void
    {
        $this->tasks[] = $task;
    }

    public function pending(): int
    {
        return count($this->tasks);
    }

    /** Esegue i compiti in ordine, anche quelli aggiunti nel frattempo; restituisce quanti ne ha eseguiti. */
    public function run(): int
    {
        $done = 0;
        while ($this->tasks !== []) {
            $task = array_shift($this->tasks);
            $done++;
            try {
                $task();
            } catch (Throwable $e) {
                error_log('Dopo la risposta: ' . get_class($e) . ': ' . $e->getMessage());
            }
        }

        return $done;
    }
}

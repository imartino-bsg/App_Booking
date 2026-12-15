<?php

declare(strict_types=1);

namespace App\Security;

final class Session
{
    public const LIFETIME = 43200;

    private bool $started = false;
    /** @var array<string,mixed>|null null = sessione PHP reale */
    private ?array $memory;
    /** Identificativo simulato della sessione in memoria, cambiato da regenerate(). */
    private string $memoryId;

    private function __construct(
        ?array $memory,
        private readonly bool $secure,
        private readonly string $cookiePath,
        private readonly ?string $savePath = null,
    ) {
        $this->memory = $memory;
        $this->memoryId = bin2hex(random_bytes(16));
    }

    /** Sessione reale, avviata solo al primo utilizzo (le pagine che non la toccano non inviano cookie). */
    public static function lazy(bool $secure, string $cookiePath = '/', ?string $savePath = null): self
    {
        return new self(null, $secure, $cookiePath === '' ? '/' : $cookiePath, $savePath);
    }

    public static function forTesting(): self
    {
        return new self([], false, '/');
    }

    /** Cartella dei file di sessione (null = quella predefinita del server). */
    public function savePath(): ?string
    {
        return $this->savePath;
    }

    /**
     * Impostazioni da applicare prima di session_start(). Sugli hosting condivisi la cartella di sessione predefinita
     * è comune a tutti i siti e un cron del server la ripulisce dopo circa 24 minuti: usiamo una cartella nostra
     * (sotto data/, già protetta da data/.htaccess) con la nostra raccolta dei rifiuti, così la durata è rispettata.
     */
    public function prepareStorage(): void
    {
        ini_set('session.gc_maxlifetime', (string) self::LIFETIME);
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        if ($this->savePath === null) {
            return;
        }
        if (!is_dir($this->savePath) && !@mkdir($this->savePath, 0700, true) && !is_dir($this->savePath)) {
            // Cartella non creabile: si resta su quella del server piuttosto che bloccare il sito.
            error_log('Sessione: cartella non creabile, uso quella predefinita: ' . $this->savePath);
            return;
        }
        ini_set('session.save_path', $this->savePath);
    }

    public function start(bool $secure): void
    {
        if ($this->memory !== null || $this->started) {
            return;
        }
        $this->prepareStorage();
        session_set_cookie_params([
            'lifetime' => self::LIFETIME,
            'path' => $this->cookiePath,
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
        $this->started = true;
    }

    /** Rilascia il lock di sessione: da chiamare prima di inviare la risposta. */
    public function close(): void
    {
        if ($this->memory === null && $this->started) {
            session_write_close();
            $this->started = false;
        }
    }

    public function get(string $k, mixed $d = null): mixed
    {
        return $this->data()[$k] ?? $d;
    }

    public function set(string $k, mixed $v): void
    {
        if ($this->memory !== null) {
            $this->memory[$k] = $v;
            return;
        }
        $this->ensureStarted();
        $_SESSION[$k] = $v;
    }

    public function remove(string $k): void
    {
        if ($this->memory !== null) {
            unset($this->memory[$k]);
            return;
        }
        $this->ensureStarted();
        unset($_SESSION[$k]);
    }

    /** Identificativo della sessione (avvia quella reale se serve). */
    public function id(): string
    {
        if ($this->memory !== null) {
            return $this->memoryId;
        }
        $this->ensureStarted();

        return (string) session_id();
    }

    public function regenerate(): void
    {
        if ($this->memory !== null) {
            $this->memoryId = bin2hex(random_bytes(16));
            return;
        }
        $this->ensureStarted();
        session_regenerate_id(true);
    }

    /** Con $msg salva un messaggio; senza, lo legge e lo cancella. */
    public function flash(string $k, ?string $msg = null): ?string
    {
        $key = '_flash_' . $k;
        if ($msg !== null) {
            $this->set($key, $msg);
            return null;
        }
        $value = $this->get($key);
        $this->remove($key);

        return is_string($value) ? $value : null;
    }

    /** @return array<string,mixed> */
    private function data(): array
    {
        if ($this->memory !== null) {
            return $this->memory;
        }
        $this->ensureStarted();

        return $_SESSION;
    }

    private function ensureStarted(): void
    {
        if (!$this->started) {
            $this->start($this->secure);
        }
    }
}

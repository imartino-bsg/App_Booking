<?php

declare(strict_types=1);

namespace App\Config;

use RuntimeException;

final class InstallConfig
{
    /** @param array<string,mixed> $data */
    private function __construct(private readonly array $data)
    {
    }

    /**
     * File mancante: configurazione vuota, non installata. Un file che non restituisce un array vale come
     * configurazione vuota. Il file viene incluso: un errore di sintassi lancia ParseError, un file presente
     * ma non leggibile produce un warning di include e vale come vuoto.
     */
    public static function load(string $path): self
    {
        if (!is_file($path)) {
            return new self([]);
        }
        $data = (static function (string $__path) {
            return include $__path;
        })($path);

        return new self(is_array($data) ? $data : []);
    }

    /**
     * Config in memoria, non letta da file: serve alla procedura guidata e alla sezione tecnica per provare
     * i valori del form (es. l'email di prova) prima di salvarli.
     * @param array<string,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self($data);
    }

    public function isInstalled(): bool
    {
        $dsn = $this->get('db.dsn');

        return is_string($dsn) && trim($dsn) !== '';
    }

    public function isDev(): bool
    {
        return $this->get('app.env') === 'dev';
    }

    public function get(string $dottedKey, mixed $default = null): mixed
    {
        $value = $this->data;
        foreach (explode('.', $dottedKey) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }

        return $value;
    }

    /** @return array<string,mixed> */
    public function all(): array
    {
        return $this->data;
    }

    /**
     * Scrittura atomica: file temporaneo nella stessa cartella, creato già con permessi 0640 (umask 0137, il file
     * contiene password), poi rinominato sul file finale. In caso di errore il file esistente resta com'era e il
     * messaggio dice quale passo è fallito.
     * @param array<string,mixed> $data
     * @param (\Closure(string):void)|null $afterTmpWrite chiamata col percorso del file temporaneo appena scritto,
     *        prima di chmod e rename (test: verifica dei permessi con cui il file nasce)
     */
    public static function write(string $path, array $data, ?\Closure $afterTmpWrite = null): void
    {
        $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $code = '<?php return ' . var_export($data, true) . ";\n";
        $oldUmask = umask(0137);
        try {
            error_clear_last();
            if (@file_put_contents($tmp, $code) !== strlen($code)) {
                throw new RuntimeException(self::failure($path, 'file temporaneo non scritto'));
            }
            if ($afterTmpWrite !== null) {
                $afterTmpWrite($tmp);
            }
            if (!@chmod($tmp, 0640)) {
                throw new RuntimeException(self::failure($path, 'permessi del file temporaneo non impostati'));
            }
            if (!@rename($tmp, $path)) {
                throw new RuntimeException(self::failure($path, 'sostituzione del file non riuscita'));
            }
        } catch (\Throwable $e) {
            @unlink($tmp);
            throw $e;
        } finally {
            umask($oldUmask);
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
    }

    /**
     * Come write(), ma solo se il file non esiste ancora: il nome viene riservato con una creazione esclusiva
     * (fopen 'x', atomica anche tra due richieste parallele) e poi sostituito dal file completo.
     * @param array<string,mixed> $data
     * @throws ConfigExists se il file c'è già (non viene toccato)
     */
    public static function writeNew(string $path, array $data): void
    {
        $oldUmask = umask(0137);
        try {
            $reserved = @fopen($path, 'x');
        } finally {
            umask($oldUmask);
        }
        if ($reserved === false) {
            if (file_exists($path)) {
                throw new ConfigExists("Il file {$path} esiste già.");
            }
            throw new RuntimeException(self::failure($path, 'file non creato'));
        }
        fclose($reserved);
        try {
            self::write($path, $data);
        } catch (\Throwable $e) {
            @unlink($path); // vuoto, riservato da noi
            throw $e;
        }
    }

    private static function failure(string $path, string $step): string
    {
        $php = error_get_last()['message'] ?? '';

        return "Impossibile salvare {$path}: {$step}" . ($php !== '' ? " ({$php})" : '');
    }
}

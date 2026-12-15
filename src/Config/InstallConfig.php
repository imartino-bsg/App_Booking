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

    /** File mancante o illeggibile: configurazione vuota, non installata. */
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
        return $this->get('db.dsn') !== null;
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

    /** @param array<string,mixed> $data */
    public static function write(string $path, array $data): void
    {
        $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $code = '<?php return ' . var_export($data, true) . ";\n";
        $oldUmask = umask(0137);
        try {
            $written = @file_put_contents($tmp, $code);
            if ($written !== strlen($code) || !@chmod($tmp, 0640) || !@rename($tmp, $path)) {
                throw new RuntimeException("Impossibile salvare {$path}");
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
}

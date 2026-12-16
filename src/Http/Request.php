<?php

declare(strict_types=1);

namespace App\Http;

final class Request
{
    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $body
     * @param array<string,mixed> $files
     * @param array<string,string> $headers chiavi minuscole
     * @param array<string,string> $params segnaposto della rotta
     */
    public function __construct(
        public readonly string $method = 'GET',
        public readonly string $path = '/',
        public readonly array $query = [],
        public readonly array $body = [],
        public readonly array $files = [],
        public readonly array $headers = [],
        public readonly string $ip = '0.0.0.0',
        public readonly array $params = [],
        private readonly ?string $rawBody = null,
    ) {
    }

    /**
     * Campo di testo del corpo del form: '' se manca o se non è una stringa (es. name[]=x manomesso), così nessun
     * form converte un array in "Array" con un avviso di PHP. Non toglie gli spazi (le password restano intatte).
     */
    public function string(string $key): string
    {
        $v = $this->body[$key] ?? '';

        return is_string($v) ? $v : '';
    }

    /** Prefisso della sottocartella di installazione: '' alla radice, '/sub' altrimenti, senza slash finale. */
    public static function basePath(string $scriptName): string
    {
        return rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
    }

    public static function fromGlobals(): self
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string) parse_url($uri, PHP_URL_PATH);
        $path = rawurldecode($path);

        // Installazione in sottocartella: toglie il prefisso della cartella dello script.
        $base = self::basePath((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
        if ($base !== '' && ($path === $base || str_starts_with($path, $base . '/'))) {
            $path = substr($path, strlen($base));
        }
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . $path;
        }

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = (string) $value;
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $headers[strtolower(str_replace('_', '-', $key))] = (string) $value;
            }
        }

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $raw = null;
        $body = $_POST;
        if (in_array($method, ['POST', 'PUT', 'DELETE', 'PATCH'], true)) {
            $raw = (string) file_get_contents('php://input');
        }

        return new self(
            $method,
            $path,
            $_GET,
            $body,
            $_FILES,
            $headers,
            (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'),
            [],
            $raw,
        );
    }

    /** @param array<string,string> $p */
    public function withParams(array $p): self
    {
        return new self(
            $this->method,
            $this->path,
            $this->query,
            $this->body,
            $this->files,
            $this->headers,
            $this->ip,
            $p,
            $this->rawBody,
        );
    }

    /** @return array<string,mixed> */
    public function json(): array
    {
        $raw = $this->rawBody ?? '';
        if ($raw === '') {
            return [];
        }
        $data = json_decode($raw, true);

        return is_array($data) ? $data : [];
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}

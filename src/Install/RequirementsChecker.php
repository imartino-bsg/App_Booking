<?php

declare(strict_types=1);

namespace App\Install;

use Closure;

/**
 * Requisiti del server per l'installazione. Le verifiche che dipendono dall'ambiente (estensioni caricate,
 * riscrittura degli indirizzi) sono passate dall'esterno, così i test possono simulare un server qualsiasi.
 */
final class RequirementsChecker
{
    public const MIN_PHP = '8.1.0';
    private const EXTENSIONS = ['pdo_mysql', 'openssl', 'mbstring', 'curl', 'fileinfo'];
    /** Secondi massimi della sonda di mod_rewrite (connessione e risposta). */
    private const TIMEOUT = 3;

    private readonly Closure $extensionLoaded;

    /**
     * @param Closure():bool $rewriteProbe true se /install/rewrite-check risponde "ok" (mod_rewrite attivo)
     * @param (Closure(string):bool)|null $extensionLoaded predefinito extension_loaded
     */
    public function __construct(
        private readonly string $dataDir,
        private readonly Closure $rewriteProbe,
        ?Closure $extensionLoaded = null,
        private readonly string $phpVersion = PHP_VERSION,
    ) {
        $this->extensionLoaded = $extensionLoaded ?? static fn (string $ext): bool => extension_loaded($ext);
    }

    /** @return list<array{label:string, ok:bool, hint:string}> */
    public function check(): array
    {
        $results = [[
            'label' => 'PHP ' . self::MIN_PHP . ' o superiore (installata: ' . $this->phpVersion . ')',
            'ok' => version_compare($this->phpVersion, self::MIN_PHP, '>='),
            'hint' => 'Scegli PHP 8.1 o superiore nel pannello dell\'hosting.',
        ]];
        foreach (self::EXTENSIONS as $ext) {
            $results[] = [
                'label' => 'Estensione PHP ' . $ext,
                'ok' => ($this->extensionLoaded)($ext),
                'hint' => 'Attiva l\'estensione ' . $ext . ' nelle impostazioni PHP del pannello dell\'hosting.',
            ];
        }
        $results[] = [
            'label' => 'Cartella data/ scrivibile',
            'ok' => $this->dataDirWritable(),
            'hint' => 'Dal file manager o dal programma FTP dai alla cartella data/ i permessi di scrittura (755 o 775).',
        ];
        $results[] = [
            'label' => 'Riscrittura degli indirizzi (mod_rewrite)',
            'ok' => ($this->rewriteProbe)(),
            'hint' => 'Controlla che il file .htaccess sia stato caricato nella cartella del sito e che il piano usi Apache con mod_rewrite.',
        ];

        return $results;
    }

    /** @param list<array{label:string, ok:bool, hint:string}> $results */
    public static function allOk(array $results): bool
    {
        foreach ($results as $r) {
            if (!$r['ok']) {
                return false;
            }
        }

        return true;
    }

    /**
     * Sonda di mod_rewrite per la richiesta in corso ($server è $_SERVER): chiede {basePath}/install/rewrite-check.
     *
     * 1. Se la richiesta è arrivata direttamente (nessun header X-Forwarded-Proto/Forwarded) e SERVER_ADDR e
     *    SERVER_PORT sono validi, ci si collega al server stesso con lo schema del server (https solo con HTTPS=on):
     *    l'header Host del visitatore serve solo come nome del sito.
     * 2. Se quel tentativo fallisce, o la richiesta è passata da un proxy (TLS terminato a monte: lo schema del
     *    visitatore non è quello della porta del server), si riprova una sola volta col nome del sito come prima,
     *    sulla porta predefinita dello schema del visitatore. Esposizione invariata: solo prima dell'installazione,
     *    percorso fisso, corpo "ok".
     *
     * @param array<string, mixed> $server
     * @param (callable(string, ?string): bool)|null $probe predefinito probeUrl
     */
    public static function probeRewrite(array $server, string $basePath, ?callable $probe = null): bool
    {
        $probe ??= static fn (string $url, ?string $connectTo): bool => self::probeUrl($url, $connectTo);
        $host = (string) ($server['HTTP_HOST'] ?? '');
        if (preg_match('/^[A-Za-z0-9.-]+(:\d{1,5})?$/', $host) !== 1) {
            return false;
        }
        $path = $basePath . '/install/rewrite-check';
        $directHttps = !in_array(strtolower((string) ($server['HTTPS'] ?? '')), ['', 'off'], true);
        $forwardedProto = strtolower(trim((string) ($server['HTTP_X_FORWARDED_PROTO'] ?? '')));
        $forwarded = $forwardedProto !== '' || trim((string) ($server['HTTP_FORWARDED'] ?? '')) !== '';

        $addr = (string) ($server['SERVER_ADDR'] ?? '');
        $port = (string) ($server['SERVER_PORT'] ?? '');
        if (!$forwarded && filter_var($addr, FILTER_VALIDATE_IP) !== false && preg_match('/^\d{1,5}$/', $port) === 1) {
            $name = (string) preg_replace('/:\d+$/', '', $host);
            if ($probe(($directHttps ? 'https' : 'http') . '://' . $name . ':' . $port . $path, $addr)) {
                return true;
            }
        }

        $https = $directHttps || $forwardedProto === 'https';

        return $probe(($https ? 'https' : 'http') . '://' . $host . $path, null);
    }

    /**
     * Richiesta GET con timeout breve: true solo se la risposta diretta è 200 con corpo "ok".
     * Solo http/https e nessun reindirizzamento seguito: la sonda non deve poter essere portata altrove.
     */
    public static function probeUrl(string $url, ?string $connectTo = null): bool
    {
        return function_exists('curl_init') ? self::probeWithCurl($url, $connectTo) : self::probeWithStream($url, $connectTo);
    }

    /**
     * @param ?string $connectTo indirizzo IP a cui collegarsi al posto di quello del nome nell'URL (SERVER_ADDR): il
     *        nome viene dall'header Host del visitatore e resta solo come Host della richiesta, mai come destinazione
     */
    public static function probeWithCurl(string $url, ?string $connectTo = null): bool
    {
        if (!self::isHttpUrl($url) || ($connectTo !== null && filter_var($connectTo, FILTER_VALIDATE_IP) === false)) {
            return false;
        }
        $ch = curl_init($url);
        if ($connectTo !== null) {
            $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
            $port = (int) (parse_url($url, PHP_URL_PORT) ?? ($scheme === 'https' ? 443 : 80));
            $ip = str_contains($connectTo, ':') ? '[' . $connectTo . ']' : $connectTo;
            curl_setopt($ch, CURLOPT_RESOLVE, [parse_url($url, PHP_URL_HOST) . ':' . $port . ':' . $ip]);
        }
        curl_setopt_array($ch, [
            CURLOPT_PROXY => '', // il sito chiama sé stesso: nessun proxy dell'ambiente
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            CURLOPT_TIMEOUT => self::TIMEOUT,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return $status === 200 && is_string($body) && trim($body) === 'ok';
    }

    /** @param ?string $connectTo come in probeWithCurl */
    public static function probeWithStream(string $url, ?string $connectTo = null): bool
    {
        if (!self::isHttpUrl($url) || ($connectTo !== null && filter_var($connectTo, FILTER_VALIDATE_IP) === false)) {
            return false;
        }
        $http = ['timeout' => self::TIMEOUT, 'follow_location' => 0, 'ignore_errors' => true];
        $ssl = [];
        if ($connectTo !== null) {
            $host = (string) parse_url($url, PHP_URL_HOST);
            $port = parse_url($url, PHP_URL_PORT);
            $http['header'] = 'Host: ' . $host . ($port !== null ? ':' . $port : '');
            $ssl = ['peer_name' => $host]; // il certificato resta verificato per il nome del sito
            $ip = str_contains($connectTo, ':') ? '[' . $connectTo . ']' : $connectTo;
            $url = (string) preg_replace('#^(https?://)[^/:]+#i', '${1}' . $ip, $url);
        }
        $context = stream_context_create(['http' => $http, 'ssl' => $ssl]);
        $body = @file_get_contents($url, false, $context);
        $headers = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? null);
        $statusLine = is_array($headers) ? (string) ($headers[0] ?? '') : '';

        return preg_match('#^HTTP/\S+\s+200(\s|$)#', $statusLine) === 1 && is_string($body) && trim($body) === 'ok';
    }

    private static function isHttpUrl(string $url): bool
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return $scheme === 'http' || $scheme === 'https';
    }

    private function dataDirWritable(): bool
    {
        if (!is_dir($this->dataDir) && !@mkdir($this->dataDir, 0775, true) && !is_dir($this->dataDir)) {
            return false;
        }

        return is_writable($this->dataDir);
    }
}

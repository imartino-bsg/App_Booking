<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use InvalidArgumentException;

/**
 * Immagini caricate dal titolare in una cartella (data/uploads): tipo letto dal contenuto, nome casuale, mai quello
 * del cliente. Il passo di spostamento si può sostituire per istanza (test: i file di prova non arrivano via HTTP).
 */
final class Uploads
{
    private const EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    /** Nomi generati da store(): solo questi si cancellano. */
    private const NAME = '/^[0-9a-f]{32}\.(jpg|png|webp)$/D';

    /** @param (Closure(string,string):bool)|null $mover predefinito is_uploaded_file + move_uploaded_file */
    public function __construct(
        private readonly string $dir,
        private readonly ?Closure $mover = null,
    ) {
    }

    /**
     * @param array<string,mixed> $file elemento di $_FILES
     * @param array<string> $allowedMime
     * @return string nome del file salvato nella cartella
     * @throws InvalidArgumentException con il messaggio da mostrare al titolare
     */
    public function store(
        array $file,
        array $allowedMime = ['image/jpeg', 'image/png', 'image/webp'],
        int $maxBytes = 5242880,
    ): string {
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new InvalidArgumentException('Il file supera 5 MB.');
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($error !== UPLOAD_ERR_OK || $tmp === '' || !is_file($tmp)) {
            throw new InvalidArgumentException('Caricamento non riuscito: riprova.');
        }
        if (filesize($tmp) > $maxBytes) {
            throw new InvalidArgumentException('Il file supera 5 MB.');
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if (!is_string($mime) || !in_array($mime, $allowedMime, true) || !isset(self::EXTENSIONS[$mime])) {
            throw new InvalidArgumentException('Formato non supportato: usa JPG, PNG o WebP.');
        }

        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            throw new InvalidArgumentException('Caricamento non riuscito: riprova.');
        }
        $name = bin2hex(random_bytes(16)) . '.' . self::EXTENSIONS[$mime];
        $target = rtrim($this->dir, '/\\') . '/' . $name;
        $moved = $this->mover !== null
            ? ($this->mover)($tmp, $target)
            : is_uploaded_file($tmp) && move_uploaded_file($tmp, $target);
        if (!$moved) {
            throw new InvalidArgumentException('Caricamento non riuscito: riprova.');
        }

        return $name;
    }

    /**
     * Toglie dal disco un file non più usato (foto sostituita o rimossa), da chiamare dopo il commit. Solo nomi
     * generati da store(), dentro la cartella; un file già assente non è un errore.
     */
    public function delete(?string $name): void
    {
        if ($name === null || preg_match(self::NAME, $name) !== 1) {
            return;
        }
        $path = rtrim($this->dir, '/\\') . '/' . $name;
        if (is_file($path) && !@unlink($path)) {
            error_log('Caricamenti: impossibile cancellare ' . $name);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/** Salvataggio sicuro di immagini caricate: tipo letto dal contenuto, nome casuale, mai quello del cliente. */
final class Uploads
{
    private const EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /** @var (callable(string,string):bool)|null sostituto di move_uploaded_file (solo test) */
    private static $mover = null;

    /** Sostituisce il passo di spostamento, che in produzione accetta solo file caricati via HTTP. */
    public static function useMover(?callable $mover): void
    {
        self::$mover = $mover;
    }

    /**
     * @param array<string,mixed> $file elemento di $_FILES
     * @param array<string> $allowedMime
     * @return string nome del file salvato in $dir
     * @throws InvalidArgumentException con il messaggio da mostrare al titolare
     */
    public static function store(
        array $file,
        string $dir,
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

        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new InvalidArgumentException('Caricamento non riuscito: riprova.');
        }
        $name = bin2hex(random_bytes(16)) . '.' . self::EXTENSIONS[$mime];
        $target = rtrim($dir, '/\\') . '/' . $name;
        $moved = self::$mover !== null
            ? (self::$mover)($tmp, $target)
            : is_uploaded_file($tmp) && move_uploaded_file($tmp, $target);
        if (!$moved) {
            throw new InvalidArgumentException('Caricamento non riuscito: riprova.');
        }

        return $name;
    }
}

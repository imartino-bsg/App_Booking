<?php

declare(strict_types=1);

namespace App\Web;

use App\Http\Request;
use App\Http\Response;

/** Serve i file caricati dal titolare (data/uploads), solo con nomi generati da Uploads::store. */
final class MediaController
{
    private const TYPES = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

    public function __construct(private readonly string $uploadsDir)
    {
    }

    public function serve(Request $r): Response
    {
        $name = $r->params['name'] ?? '';
        if (preg_match('/^[0-9a-f]{32}\.(jpg|png|webp)$/', $name, $m) !== 1) {
            return self::notFound();
        }
        $base = realpath($this->uploadsDir);
        $file = $base === false ? false : realpath($base . '/' . $name);
        // realpath risolve i collegamenti simbolici: un file fuori dalla cartella degli upload non si serve.
        if ($file === false || !str_starts_with($file, $base . DIRECTORY_SEPARATOR) || !is_file($file)) {
            return self::notFound();
        }
        $body = file_get_contents($file);
        if ($body === false) {
            return self::notFound();
        }

        return new Response(200, $body, [
            'Content-Type' => self::TYPES[$m[1]],
            'Cache-Control' => 'public, max-age=604800',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private static function notFound(): Response
    {
        return Response::html('Non trovato', 404);
    }
}

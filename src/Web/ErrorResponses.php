<?php

declare(strict_types=1);

namespace App\Web;

use App\Http\Response;
use App\Support\Branding;
use App\View;

/** Risposte di errore dell'applicazione (accesso negato, pagina inesistente) con i loro testi. */
final class ErrorResponses
{
    public const UNAUTHENTICATED = 'Non autenticato';
    public const FORBIDDEN = 'Non consentito';
    public const NOT_FOUND = 'Non trovato';
    public const NOT_ALLOWED = 'Metodo non consentito';
    private const FORBIDDEN_PAGE = 'Accesso non consentito';
    private const NOT_FOUND_PAGE = 'Pagina non trovata';
    private const NOT_ALLOWED_PAGE = 'Richiesta non consentita';
    private const TO_ADMIN = "Torna all'area riservata";
    private const TO_HOME = 'Vai alla pagina iniziale';

    public function __construct(
        private readonly View $view,
        private readonly Branding $branding,
        private readonly string $basePath,
    ) {
    }

    public function unauthenticatedJson(): Response
    {
        return Response::json(['error' => self::UNAUTHENTICATED], 401);
    }

    public function forbidden(bool $api): Response
    {
        return $api
            ? Response::json(['error' => self::FORBIDDEN], 403)
            : $this->page(self::FORBIDDEN_PAGE, self::TO_ADMIN, '/admin', 403);
    }

    public function notFound(bool $api = false): Response
    {
        return $api
            ? Response::json(['error' => self::NOT_FOUND], 404)
            : $this->page(self::NOT_FOUND_PAGE, self::TO_HOME, '/', 404);
    }

    public function methodNotAllowed(bool $api): Response
    {
        return $api
            ? Response::json(['error' => self::NOT_ALLOWED], 405)
            : $this->page(self::NOT_ALLOWED_PAGE, self::TO_HOME, '/', 405);
    }

    /** Percorso relativo all'app: /api/... e /admin/api/... rispondono in JSON. */
    public static function isApi(string $path): bool
    {
        return str_starts_with($path, '/api/') || str_starts_with($path, '/admin/api/');
    }

    private function page(string $heading, string $linkText, string $link, int $status): Response
    {
        $content = $this->view->render('errors/message', [
            'heading' => $heading,
            'linkText' => $linkText,
            'linkHref' => $this->basePath . $link,
        ]);

        return Response::html($this->view->render('layout/public', [
            'title' => $heading . ' · ' . $this->branding->salonName(),
            'content' => $content,
            'branding' => $this->branding,
        ]), $status);
    }
}

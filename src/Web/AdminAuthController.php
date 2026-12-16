<?php

declare(strict_types=1);

namespace App\Web;

use App\Http\Request;
use App\Http\Response;
use App\Security\AdminAuth;
use App\Security\Csrf;
use App\Security\Session;
use App\Security\TooManyAttempts;
use App\Support\AfterResponse;
use App\Support\Branding;
use App\View;
use InvalidArgumentException;
use Throwable;

final class AdminAuthController
{
    public function __construct(
        private readonly AdminAuth $auth,
        private readonly Csrf $csrf,
        private readonly Session $session,
        private readonly View $view,
        private readonly Branding $branding,
        private readonly AfterResponse $afterResponse,
        private readonly string $basePath,
    ) {
    }

    public function loginForm(Request $r): Response
    {
        if ($this->auth->current() !== null) {
            return Response::redirect($this->basePath . '/admin');
        }

        return $this->page('admin/login', 'Accesso area riservata', [
            'error' => null,
            'notice' => $this->session->flash('notice'),
            'email' => '',
        ]);
    }

    public function login(Request $r): Response
    {
        $email = (string) ($r->body['email'] ?? '');
        $form = fn (?string $error, int $status = 200): Response => $this->page('admin/login', 'Accesso area riservata', [
            'error' => $error,
            'notice' => null,
            'email' => $email,
        ], $status);

        if (!$this->csrf->check($this->token($r))) {
            return $form('Sessione scaduta. Riprova.', 403);
        }
        try {
            $user = $this->auth->attempt($email, (string) ($r->body['password'] ?? ''), $r->ip);
        } catch (TooManyAttempts) {
            return $form('Troppi tentativi. Riprova tra 15 minuti.', 429);
        }
        if ($user === null) {
            return $form('Email o password non corretti.', 401);
        }

        return Response::redirect($this->basePath . '/admin');
    }

    public function logout(Request $r): Response
    {
        if (!$this->csrf->check($this->token($r))) {
            // Come gli altri POST: 403 con un messaggio, la sessione resta aperta.
            return $this->page('errors/message', 'Sessione scaduta', [
                'heading' => 'Sessione scaduta: ricarica la pagina e riprova.',
                'linkText' => "Torna all'area riservata",
                'linkHref' => $this->basePath . '/admin',
            ], 403);
        }
        $this->auth->logout();

        return Response::redirect($this->basePath . '/admin/login');
    }

    public function resetRequestForm(Request $r): Response
    {
        return $this->page('admin/password-reset', 'Password dimenticata', ['sent' => false, 'error' => null]);
    }

    public function resetRequest(Request $r): Response
    {
        if (!$this->csrf->check($this->token($r))) {
            return $this->page('admin/password-reset', 'Password dimenticata', ['sent' => false, 'error' => 'Sessione scaduta. Riprova.'], 403);
        }
        // Ricerca dell'account, token ed email dopo l'invio della risposta: stessa pagina e stessi tempi per un
        // account esistente o no, e per un invio riuscito o fallito.
        $email = is_string($r->body['email'] ?? null) ? $r->body['email'] : '';
        $this->afterResponse->defer(function () use ($email): void {
            try {
                $this->auth->startReset($email);
            } catch (Throwable $e) {
                error_log('Reset password: ' . $e->getMessage());
            }
        });

        return $this->page('admin/password-reset', 'Password dimenticata', ['sent' => true, 'error' => null]);
    }

    public function resetForm(Request $r): Response
    {
        $token = (string) ($r->query['token'] ?? '');

        return $this->resetPage($token, $this->auth->resetTokenValid($token), null);
    }

    public function resetSubmit(Request $r): Response
    {
        $token = (string) ($r->body['token'] ?? '');
        if (!$this->csrf->check($this->token($r))) {
            return $this->resetPage($token, true, 'Sessione scaduta. Riprova.', 403);
        }
        $password = (string) ($r->body['password'] ?? '');
        if ($password !== (string) ($r->body['password2'] ?? '')) {
            return $this->resetPage($token, true, 'Le due password non coincidono.', 422);
        }
        try {
            $done = $this->auth->completeReset($token, $password);
        } catch (InvalidArgumentException $e) {
            return $this->resetPage($token, true, $e->getMessage(), 422);
        }
        if (!$done) {
            return $this->resetPage($token, false, null, 400);
        }
        $this->session->flash('notice', 'Password aggiornata. Accedi con la nuova password.');

        return Response::redirect($this->basePath . '/admin/login');
    }

    private function resetPage(string $token, bool $valid, ?string $error, int $status = 200): Response
    {
        return $this->page('admin/reset', 'Nuova password', ['token' => $token, 'valid' => $valid, 'error' => $error], $status);
    }

    private function token(Request $r): ?string
    {
        $t = $r->body['_csrf'] ?? null;

        return is_string($t) ? $t : null;
    }

    /** @param array<string,mixed> $data */
    private function page(string $template, string $title, array $data, int $status = 200): Response
    {
        $content = $this->view->render($template, $data + [
            'csrf' => $this->csrf->token(),
            'salonName' => $this->branding->salonName(),
            'logoUrl' => $this->branding->logoUrl($this->basePath),
        ]);

        return Response::html($this->view->render('layout/admin', [
            'title' => $title,
            'content' => $content,
            'adminUser' => null,
            'branding' => $this->branding,
            'csrf' => $this->csrf->token(),
        ]), $status);
    }
}

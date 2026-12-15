<?php

declare(strict_types=1);

namespace App\Web;

use App\Auth\CustomerAuth;
use App\Auth\FakeGoogleOAuth;
use App\Auth\GoogleOAuthProvider;
use App\Customers\CustomerRepository;
use App\Http\Request;
use App\Http\Response;
use App\Security\Csrf;
use App\Security\Session;
use App\Support\Branding;
use App\View;
use Throwable;

final class GoogleAuthController
{
    private const DEFAULT_RETURN = '/account';

    public function __construct(
        private readonly GoogleOAuthProvider $google,
        private readonly CustomerAuth $auth,
        private readonly CustomerRepository $customers,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly View $view,
        private readonly Branding $branding,
        private readonly string $basePath,
    ) {
    }

    public function start(Request $r): Response
    {
        $return = $r->query['return'] ?? '';
        $state = bin2hex(random_bytes(16));
        $this->session->set('google_state', $state);
        $this->session->set('google_return', self::safeReturn(is_string($return) ? $return : ''));

        return Response::redirect($this->google->authorizationUrl($state));
    }

    public function callback(Request $r): Response
    {
        $state = $r->query['state'] ?? null;
        $expected = $this->session->get('google_state');
        if (!is_string($state) || !is_string($expected) || $expected === '' || !hash_equals($expected, $state)) {
            return $this->failure();
        }

        $fake = $this->google instanceof FakeGoogleOAuth && ($r->query['fake'] ?? null) === '1';
        if ($fake && !isset($r->query['email'])) {
            return $this->page('booking/fake-google', 'Accesso con Google (prova)', ['state' => $state]);
        }

        // Da qui lo state è consumato: vale una sola volta.
        $this->session->remove('google_state');

        try {
            if ($fake) {
                $code = FakeGoogleOAuth::code((string) $r->query['email'], (string) ($r->query['name'] ?? ''));
            } else {
                $code = $r->query['code'] ?? null;
                if (isset($r->query['error']) || !is_string($code) || $code === '') {
                    error_log('Login Google: ' . (is_string($r->query['error'] ?? null) ? $r->query['error'] : 'codice mancante'));
                    return $this->failure();
                }
            }
            $identity = $this->google->identityFromCode($code);
        } catch (Throwable $e) {
            error_log('Login Google fallito: ' . get_class($e) . ': ' . $e->getMessage());
            return $this->failure();
        }

        $return = $this->session->get('google_return');
        $this->session->remove('google_return');
        $return = self::safeReturn(is_string($return) ? $return : '');

        $customer = $this->customers->findByGoogleSub($identity->sub);
        if ($customer !== null && $customer->phone !== null && $customer->phone !== '') {
            $this->auth->login($customer);

            return Response::redirect($this->basePath . $return);
        }

        // Una sola identità per sessione: chi era già collegato con un altro account esce prima.
        $this->auth->logout();
        $this->session->set('pending_google', [
            'sub' => $identity->sub,
            'email' => $identity->email,
            'name' => $identity->name,
        ]);

        return Response::redirect($this->basePath . '/prenota/telefono');
    }

    public function logout(Request $r): Response
    {
        $t = $r->body['_csrf'] ?? null;
        if ($this->csrf->check(is_string($t) ? $t : null)) {
            $this->auth->logout();
        }

        return Response::redirect($this->basePath . '/');
    }

    /** Solo percorsi interni: un solo '/' iniziale, niente '//', backslash, caratteri di controllo. */
    public static function safeReturn(string $path): string
    {
        if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//')
            || str_contains($path, '\\') || preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
            return self::DEFAULT_RETURN;
        }

        return $path;
    }

    private function failure(): Response
    {
        return $this->page('booking/google-error', 'Accesso non riuscito', [], 400);
    }

    /** @param array<string,mixed> $data */
    private function page(string $template, string $title, array $data, int $status = 200): Response
    {
        $content = $this->view->render($template, $data + ['salonName' => $this->branding->salonName()]);

        return Response::html($this->view->render('layout/public', [
            'title' => $title,
            'content' => $content,
            'branding' => $this->branding,
        ]), $status);
    }
}

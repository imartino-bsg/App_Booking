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
    private const EXPIRED = 'Sessione scaduta. Ricarica la pagina e riprova.';
    private const TO_HOME = 'Vai alla pagina iniziale';

    public function __construct(
        private readonly GoogleOAuthProvider $google,
        private readonly CustomerAuth $auth,
        private readonly CustomerRepository $customers,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly View $view,
        private readonly Branding $branding,
        private readonly string $basePath,
        private readonly string $baseUrl,
    ) {
    }

    public function start(Request $r): Response
    {
        if (trim($this->baseUrl) === '') {
            // Senza indirizzo assoluto Google rifiuterebbe il redirect_uri: meglio fermarsi qui e dirlo nel log.
            error_log('Login Google non disponibile: app.base_url non configurato (serve l\'indirizzo completo del sito, es. https://www.salone.it).');

            return $this->failure(500);
        }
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
        if ($fake && (!is_string($r->query['email'] ?? '') || !is_string($r->query['name'] ?? ''))) {
            return $this->failure();
        }
        if ($fake && !isset($r->query['email'])) {
            return $this->page('booking/fake-google', 'Accesso con Google (prova)', ['state' => $state]);
        }

        // Da qui lo state è consumato: vale una sola volta.
        $this->session->remove('google_state');

        try {
            if ($fake) {
                $code = FakeGoogleOAuth::code($r->query['email'], $r->query['name'] ?? '');
            } else {
                $code = $r->query['code'] ?? null;
                if (isset($r->query['error']) || !is_string($code) || $code === '') {
                    $error = $r->query['error'] ?? null;
                    error_log('Login Google: ' . (is_string($error) ? self::logSafe($error) : 'codice mancante'));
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
        if (!$this->csrf->check(is_string($t) ? $t : null)) {
            return $this->page('errors/message', self::EXPIRED, [
                'heading' => self::EXPIRED,
                'linkText' => self::TO_HOME,
                'linkHref' => $this->basePath . '/',
            ], 400);
        }
        $this->auth->logout();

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

    /** Il parametro "error" arriva dall'indirizzo: nel log solo [A-Za-z0-9_.-], al massimo 64 caratteri. */
    private static function logSafe(string $value): string
    {
        return substr((string) preg_replace('/[^A-Za-z0-9_.-]/', '', $value), 0, 64);
    }

    private function failure(int $status = 400): Response
    {
        return $this->page('booking/google-error', 'Accesso non riuscito', [], $status);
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

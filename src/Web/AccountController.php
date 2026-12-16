<?php

declare(strict_types=1);

namespace App\Web;

use App\Auth\CustomerAuth;
use App\Booking\Appointment;
use App\Booking\AppointmentRepository;
use App\Booking\BookingService;
use App\Booking\CancellationTooLate;
use App\Booking\NotFound;
use App\Clock;
use App\Config\InstallConfig;
use App\Config\Settings;
use App\Customers\Customer;
use App\Db\Database;
use App\Http\Request;
use App\Http\Response;
use App\Notify\IcsGenerator;
use App\Notify\Mailer;
use App\Security\Csrf;
use App\Support\Branding;
use App\Support\ItalianDate;
use App\View;
use Closure;
use Throwable;

/**
 * Area cliente: prenotazioni future (solo quelle fatte online), disdetta, file calendario, richiesta di cancellazione dati.
 * L'esito delle azioni torna nella query `esito` (testi fissi qui sotto): dopo aver chiuso la sessione per le
 * operazioni lente non si può più scrivere un messaggio flash.
 */
final class AccountController
{
    private const ACCOUNT = '/account';

    private const OUTCOMES = [
        'disdetta' => ['ok', 'Prenotazione disdetta.'],
        'troppo-tardi' => ['error', 'Mancano meno di %d ore: per disdire chiama il salone.'],
        'richiesta-inviata' => ['ok', 'Richiesta inviata al salone. Ti contatterà per conferma.'],
        'richiesta-fallita' => ['error', 'Non è stato possibile inviare la richiesta, chiama il salone.'],
    ];

    /** @param Closure():void $closeSession rilascia il lock di sessione prima delle operazioni lente */
    public function __construct(
        private readonly CustomerAuth $auth,
        private readonly AppointmentRepository $appointments,
        private readonly BookingService $booking,
        private readonly Database $db,
        private readonly Mailer $mailer,
        private readonly IcsGenerator $ics,
        private readonly Csrf $csrf,
        private readonly View $view,
        private readonly Branding $branding,
        private readonly Settings $settings,
        private readonly InstallConfig $config,
        private readonly Clock $clock,
        private readonly string $basePath,
        private readonly Closure $closeSession,
    ) {
    }

    public function index(Request $r): Response
    {
        $customer = $this->auth->current();
        if ($customer === null) {
            return $this->toLogin();
        }
        $now = $this->clock->now();
        $deadline = $this->settings->int('cancel_deadline_hours');
        $limit = $now->modify('+' . $deadline . ' hours');
        $rows = [];
        foreach ($this->appointments->upcomingForCustomer((int) $customer->id, $now) as $a) {
            if ($a->source !== 'web') {
                continue;
            }
            $rows[] = [
                'id' => $a->id,
                'date' => ItalianDate::long($a->start),
                'time' => ItalianDate::time($a->start),
                'services' => array_map(static fn ($s): string => $s->name, $a->services),
                'canCancel' => $a->start >= $limit,
            ];
        }
        $esito = is_string($r->query['esito'] ?? null) ? (self::OUTCOMES[$r->query['esito']] ?? null) : null;
        $phone = trim($this->settings->get('salon_phone'));

        return $this->render('account/index', 'Le mie prenotazioni', [
            'csrf' => $this->csrf->token(),
            'customerName' => $customer->name,
            'rows' => $rows,
            'outcome' => $esito === null ? null : ['type' => $esito[0], 'text' => sprintf($esito[1], $deadline)],
            'salonPhone' => $phone,
            'salonPhoneHref' => preg_replace('/[^0-9+]/', '', $phone),
        ]);
    }

    public function cancel(Request $r): Response
    {
        if (!$this->csrfOk($r)) {
            return $this->forbidden();
        }
        $customer = $this->auth->current();
        if ($customer === null) {
            return $this->toLogin();
        }
        $a = $this->owned($r->params['id'] ?? '', $customer);
        if ($a === null) {
            return $this->notFound();
        }

        ($this->closeSession)();
        try {
            $this->booking->cancelByCustomer($a->id, (int) $customer->id, $this->clock->now());
        } catch (CancellationTooLate) {
            return $this->back('troppo-tardi');
        } catch (NotFound) {
            return $this->notFound();
        }

        return $this->back('disdetta');
    }

    public function ics(Request $r): Response
    {
        $customer = $this->auth->current();
        if ($customer === null) {
            return $this->toLogin();
        }
        $a = $this->owned($r->params['id'] ?? '', $customer);
        if ($a === null) {
            return $this->notFound();
        }
        $host = parse_url((string) $this->config->get('app.base_url', ''), PHP_URL_HOST);
        $body = $this->ics->forAppointment(
            $a,
            $this->branding->salonName(),
            $this->settings->get('salon_address'),
            is_string($host) && $host !== '' ? $host : 'localhost',
            $this->clock->now()->getTimezone()->getName(),
        );

        return new Response(200, $body, [
            'Content-Type' => IcsGenerator::MIME,
            'Content-Disposition' => 'attachment; filename="appuntamento.ics"',
        ]);
    }

    public function requestDeletion(Request $r): Response
    {
        if (!$this->csrfOk($r)) {
            return $this->forbidden();
        }
        $customer = $this->auth->current();
        if ($customer === null) {
            return $this->toLogin();
        }
        $to = $this->deletionRecipient();
        if ($to === null) {
            error_log('Richiesta cancellazione dati: nessun destinatario (salon_email vuoto e nessun titolare).');

            return $this->back('richiesta-fallita');
        }

        ($this->closeSession)();
        try {
            $this->sendDeletionRequest($to, $customer);
        } catch (Throwable $e) {
            error_log('Richiesta cancellazione dati non inviata: ' . $e->getMessage());

            return $this->back('richiesta-fallita');
        }

        return $this->back('richiesta-inviata');
    }

    private function sendDeletionRequest(string $to, Customer $c): void
    {
        $subject = 'Richiesta cancellazione dati: ' . $c->name;
        $data = [
            'salonName' => $this->branding->salonName(),
            'color' => $this->branding->primaryColor(),
            'customerName' => $c->name,
            'customerEmail' => (string) $c->email,
            'customerPhone' => (string) $c->phone,
        ];
        $body = $this->view->render('email/data-deletion-request', $data);
        $html = $this->view->render('email/layout', $data + ['title' => $subject, 'body' => $body]);
        $text = "Il cliente ha chiesto la cancellazione dei propri dati.\n\nNome: {$c->name}\nEmail: {$data['customerEmail']}\nTelefono: {$data['customerPhone']}\n";
        $this->mailer->send($to, $this->branding->salonName(), $subject, $html, $text, []);
    }

    /** Email del salone, altrimenti del primo titolare. */
    private function deletionRecipient(): ?string
    {
        $email = trim($this->settings->get('salon_email'));
        if ($email !== '') {
            return $email;
        }
        $owner = $this->db->value("SELECT email FROM admin_users WHERE role = 'owner' ORDER BY id LIMIT 1");

        return is_string($owner) && trim($owner) !== '' ? trim($owner) : null;
    }

    /** Appuntamento confermato, prenotato online, del cliente; altrimenti null. */
    private function owned(string $id, Customer $customer): ?Appointment
    {
        if (preg_match('/^[1-9]\d{0,9}$/', $id) !== 1) {
            return null;
        }
        $a = $this->appointments->findById((int) $id);

        return $a !== null && $a->customerId === $customer->id && $a->source === 'web' && $a->status === 'confirmed' ? $a : null;
    }

    private function csrfOk(Request $r): bool
    {
        $t = $r->body['_csrf'] ?? null;

        return $this->csrf->check(is_string($t) ? $t : null);
    }

    private function back(string $outcome): Response
    {
        return Response::redirect($this->basePath . self::ACCOUNT . '?esito=' . $outcome);
    }

    private function toLogin(): Response
    {
        return Response::redirect($this->basePath . '/auth/google?return=' . self::ACCOUNT);
    }

    private function forbidden(): Response
    {
        return $this->message('Sessione scaduta', 'Sessione scaduta. Torna indietro e riprova.', 403);
    }

    private function notFound(): Response
    {
        return $this->message('Pagina non trovata', 'Pagina non trovata.', 404);
    }

    private function message(string $title, string $text, int $status): Response
    {
        $content = '<section class="card auth-card"><h1>' . View::e($text) . '</h1><p><a class="text-link" href="'
            . View::e($this->basePath . self::ACCOUNT) . '">Le mie prenotazioni</a></p></section>';

        return $this->layout($title, $content, $status);
    }

    /** @param array<string,mixed> $data */
    private function render(string $template, string $title, array $data): Response
    {
        return $this->layout($title, $this->view->render($template, $data), 200);
    }

    private function layout(string $title, string $content, int $status): Response
    {
        return Response::html($this->view->render('layout/public', [
            'title' => $title . ' · ' . $this->branding->salonName(),
            'content' => $content,
            'branding' => $this->branding,
        ]), $status);
    }
}

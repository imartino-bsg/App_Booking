<?php

declare(strict_types=1);

namespace App\Web;

use App\Auth\CustomerAuth;
use App\Auth\GoogleIdentity;
use App\Booking\AppointmentRepository;
use App\Booking\AppointmentService;
use App\Booking\BookingRequest;
use App\Booking\BookingService;
use App\Booking\SlotUnavailable;
use App\Catalog\OperatorRepository;
use App\Catalog\ServiceRepository;
use App\Clock;
use App\Config\Settings;
use App\Customers\Customer;
use App\Customers\CustomerRepository;
use App\Customers\PhoneNumber;
use App\Http\Request;
use App\Http\Response;
use App\Security\Csrf;
use App\Security\Session;
use App\Support\Branding;
use App\Support\DateInput;
use App\Support\ItalianDate;
use App\View;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use PDOException;

/** Pagine del percorso di prenotazione: scelta, telefono, riepilogo e conferma, prenotazione fatta. */
final class BookingController
{
    private const PENDING = 'pending_booking';
    private const FLASH = 'booking';
    private const START_FORMAT = 'Y-m-d H:i';
    private const CONFIRM = '/prenota/conferma';

    private const MSG_INVALID = 'La selezione non è valida, riprova.';
    private const MSG_TAKEN = "L'orario scelto non è più disponibile, scegline un altro.";
    private const MSG_FAILED = 'La prenotazione non è riuscita, riprova.';
    private const MSG_PHONE = 'Inserisci un numero di telefono valido.';
    private const MSG_PRIVACY = "Per prenotare devi accettare l'informativa privacy.";

    /** @param Closure():void $closeSession rilascia il lock di sessione prima delle operazioni lente */
    public function __construct(
        private readonly CatalogSelection $selection,
        private readonly ServiceRepository $services,
        private readonly OperatorRepository $operators,
        private readonly AppointmentRepository $appointments,
        private readonly BookingService $booking,
        private readonly CustomerAuth $auth,
        private readonly CustomerRepository $customers,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly View $view,
        private readonly Branding $branding,
        private readonly Settings $settings,
        private readonly Clock $clock,
        private readonly string $basePath,
        private readonly Closure $closeSession,
    ) {
    }

    public function page(Request $r): Response
    {
        $restore = null;
        $pending = $this->session->get(self::PENDING);
        if (($r->query['ripristina'] ?? null) === '1' && is_array($pending) && isset($pending['serviceIds'])) {
            $restore = ['serviceIds' => $pending['serviceIds'], 'operatorId' => $pending['operatorId'] ?? null];
        }

        return $this->render('booking/page', 'Prenota', [
            'csrf' => $this->csrf->token(),
            'flash' => $this->session->flash(self::FLASH),
            'loggedIn' => $this->auth->current() !== null,
            'today' => $this->clock->now()->format('Y-m-d'),
            'maxDays' => $this->settings->int('max_window_days'),
            'restore' => $restore,
        ]);
    }

    public function select(Request $r): Response
    {
        if (!$this->csrfOk($r)) {
            return $this->forbidden();
        }
        $services = $r->body['services'] ?? null;
        $sel = is_array($services) ? $this->selection->resolve($services, $r->body['operator'] ?? null) : null;
        $date = DateInput::day($r->body['date'] ?? null, $this->clock->now()->getTimezone());
        $time = $r->body['time'] ?? null;
        if ($sel === null || $sel['candidateIds'] === [] || $date === null
            || !is_string($time) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            $this->session->remove(self::PENDING);
            $this->session->flash(self::FLASH, self::MSG_INVALID);

            return $this->redirect('/prenota');
        }

        $this->session->set(self::PENDING, [
            'serviceIds' => array_map(static fn ($s): int => (int) $s->id, $sel['services']),
            'operatorId' => $sel['operatorId'],
            'start' => $date->format('Y-m-d') . ' ' . $time,
        ]);

        $customer = $this->auth->current();
        if ($customer === null) {
            return $this->toGoogle(self::CONFIRM);
        }

        return $this->redirect(self::hasPhone($customer) ? self::CONFIRM : '/prenota/telefono');
    }

    public function phoneForm(Request $r): Response
    {
        if ($this->phoneIdentity() === null) {
            return $this->withoutIdentity();
        }

        return $this->phonePage('', []);
    }

    public function phone(Request $r): Response
    {
        if (!$this->csrfOk($r)) {
            return $this->forbidden();
        }
        $identity = $this->phoneIdentity();
        if ($identity === null) {
            return $this->withoutIdentity();
        }

        $raw = is_string($r->body['phone'] ?? null) ? trim($r->body['phone']) : '';
        $phone = PhoneNumber::normalize($raw);
        $errors = [];
        if ($phone === null) {
            $errors[] = self::MSG_PHONE;
        }
        if (($r->body['privacy'] ?? null) !== '1') {
            $errors[] = self::MSG_PRIVACY;
        }
        if ($errors !== []) {
            return $this->phonePage($raw, $errors, 422);
        }

        try {
            $customer = $this->customers->registerGoogleCustomer($identity, (string) $phone, $this->clock->now());
        } catch (PDOException $e) {
            // Due schede che registrano lo stesso account Google insieme: vince la prima, l'altra la rilegge.
            $customer = self::isDuplicateKey($e) ? $this->customers->findByGoogleSub($identity->sub) : null;
            if ($customer === null) {
                throw $e;
            }
        }
        $this->auth->login($customer);

        return $this->redirect(is_array($this->session->get(self::PENDING)) ? self::CONFIRM : '/account');
    }

    public function confirmForm(Request $r): Response
    {
        $ctx = $this->confirmContext();
        if ($ctx instanceof Response) {
            return $ctx;
        }
        $found = $this->services->findByIds($ctx['serviceIds']);
        $rows = [];
        foreach ($ctx['serviceIds'] as $id) {
            if (!isset($found[$id])) {
                $this->session->remove(self::PENDING);
                $this->session->flash(self::FLASH, self::MSG_INVALID);

                return $this->redirect('/prenota');
            }
            $rows[] = new AppointmentService($id, $found[$id]->name, $found[$id]->durationMinutes, $found[$id]->priceFromCents);
        }
        $operator = $ctx['operatorId'] === null ? null : $this->operators->findById($ctx['operatorId']);
        $minutes = array_sum(array_map(static fn (AppointmentService $s): int => $s->durationMinutes, $rows));

        return $this->render('booking/confirm', 'Conferma la prenotazione', [
            'csrf' => $this->csrf->token(),
            'summary' => self::summary($rows, $minutes, $operator?->name, $ctx['start']),
        ]);
    }

    public function confirm(Request $r): Response
    {
        if (!$this->csrfOk($r)) {
            return $this->forbidden();
        }
        $ctx = $this->confirmContext();
        if ($ctx instanceof Response) {
            return $ctx;
        }

        // Tolta prima di sbloccare la sessione: un doppio invio non prenota due volte la stessa scelta.
        $this->session->remove(self::PENDING);
        ($this->closeSession)();
        try {
            $appointment = $this->booking->bookOnline(
                new BookingRequest($ctx['serviceIds'], $ctx['operatorId'], $ctx['start']),
                $ctx['customer'],
                $this->clock->now()
            );
        } catch (SlotUnavailable) {
            // Esito noto solo dopo la prenotazione: si riapre la sessione per rimettere la scelta e il messaggio.
            $this->session->reopen();
            $this->session->set(self::PENDING, ['serviceIds' => $ctx['serviceIds'], 'operatorId' => $ctx['operatorId']]);
            $this->session->flash(self::FLASH, self::MSG_TAKEN);

            return $this->redirect('/prenota?ripristina=1');
        } catch (InvalidArgumentException $e) {
            error_log('Prenotazione online rifiutata: ' . $e->getMessage());
            $this->session->reopen();
            $this->session->flash(self::FLASH, self::MSG_FAILED);

            return $this->redirect('/prenota');
        }

        return $this->redirect('/prenota/fatto/' . $appointment->id);
    }

    public function done(Request $r): Response
    {
        $id = $r->params['id'] ?? '';
        if (preg_match('/^[1-9]\d{0,9}$/', $id) !== 1) {
            return $this->notFound();
        }
        $customer = $this->auth->current();
        if ($customer === null) {
            return $this->toGoogle('/prenota/fatto/' . $id);
        }
        $a = $this->appointments->findById((int) $id);
        if ($a === null || $a->customerId !== $customer->id) {
            return $this->notFound();
        }
        $minutes = intdiv($a->end->getTimestamp() - $a->start->getTimestamp(), 60);

        return $this->render('booking/done', 'Prenotazione confermata', [
            'summary' => self::summary($a->services, $minutes, $this->operators->findById($a->operatorId)?->name, $a->start),
            'icsUrl' => $this->basePath . '/account/appuntamenti/' . $a->id . '.ics',
        ]);
    }

    /**
     * Scelta salvata completa e cliente collegato con telefono, altrimenti il redirect al passo mancante.
     * @return array{serviceIds: list<int>, operatorId: ?int, start: DateTimeImmutable, customer: Customer}|Response
     */
    private function confirmContext(): array|Response
    {
        $p = $this->session->get(self::PENDING);
        $start = is_array($p) && is_string($p['start'] ?? null)
            ? DateTimeImmutable::createFromFormat('!' . self::START_FORMAT, $p['start'], $this->clock->now()->getTimezone())
            : false;
        if ($start === false || !is_array($p['serviceIds'] ?? null) || $p['serviceIds'] === []) {
            return $this->redirect('/prenota');
        }
        $customer = $this->auth->current();
        if ($customer === null) {
            return $this->toGoogle(self::CONFIRM);
        }
        if (!self::hasPhone($customer)) {
            return $this->redirect('/prenota/telefono');
        }
        $operatorId = $p['operatorId'] ?? null;

        return [
            'serviceIds' => array_values(array_map('intval', $p['serviceIds'])),
            'operatorId' => is_int($operatorId) ? $operatorId : null,
            'start' => $start,
            'customer' => $customer,
        ];
    }

    /** Identità per cui chiedere il telefono: il login Google in sospeso o il cliente collegato senza telefono. */
    private function phoneIdentity(): ?GoogleIdentity
    {
        $g = $this->session->get('pending_google');
        if (is_array($g) && is_string($g['sub'] ?? null) && $g['sub'] !== '') {
            return new GoogleIdentity($g['sub'], (string) ($g['email'] ?? ''), (string) ($g['name'] ?? ''), true);
        }
        $c = $this->auth->current();
        if ($c !== null && !self::hasPhone($c) && $c->googleSub !== null && $c->googleSub !== '') {
            return new GoogleIdentity($c->googleSub, (string) $c->email, $c->name, true);
        }

        return null;
    }

    private function withoutIdentity(): Response
    {
        $c = $this->auth->current();

        return $this->redirect($c !== null && self::hasPhone($c) ? self::CONFIRM : '/prenota');
    }

    /** @param list<string> $errors */
    private function phonePage(string $phone, array $errors, int $status = 200): Response
    {
        return $this->render('booking/phone', 'Il tuo numero di telefono', [
            'csrf' => $this->csrf->token(),
            'phone' => $phone,
            'errors' => $errors,
        ], $status);
    }

    /**
     * @param array<AppointmentService> $services
     * @return array{services: list<string>, duration: string, price: ?string, operator: string, date: string, time: string}
     */
    private static function summary(array $services, int $minutes, ?string $operatorName, DateTimeImmutable $start): array
    {
        $prices = array_filter(array_map(static fn (AppointmentService $s): ?int => $s->priceFromCents, $services), 'is_int');

        return [
            'services' => array_values(array_map(static fn (AppointmentService $s): string => $s->name, $services)),
            'duration' => self::duration($minutes),
            'price' => $prices === [] ? null : 'da ' . self::euro(array_sum($prices)) . ' €',
            'operator' => $operatorName ?? 'Nessuna preferenza',
            'date' => ItalianDate::long($start),
            'time' => ItalianDate::time($start),
        ];
    }

    /** Es. "45 min", "1 h", "1 h 15 min". */
    public static function duration(int $minutes): string
    {
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        if ($h === 0) {
            return $m . ' min';
        }

        return $m === 0 ? $h . ' h' : $h . ' h ' . $m . ' min';
    }

    /** Es. 4300 → "43", 4350 → "43,50". */
    public static function euro(int $cents): string
    {
        return $cents % 100 === 0 ? (string) intdiv($cents, 100) : number_format($cents / 100, 2, ',', '.');
    }

    private static function hasPhone(Customer $c): bool
    {
        return $c->phone !== null && $c->phone !== '';
    }

    private static function isDuplicateKey(PDOException $e): bool
    {
        return (int) ($e->errorInfo[1] ?? 0) === 1062;
    }

    private function csrfOk(Request $r): bool
    {
        $t = $r->body['_csrf'] ?? null;

        return $this->csrf->check(is_string($t) ? $t : null);
    }

    private function toGoogle(string $return): Response
    {
        return $this->redirect('/auth/google?return=' . $return);
    }

    private function redirect(string $path): Response
    {
        return Response::redirect($this->basePath . $path);
    }

    private function forbidden(): Response
    {
        return $this->message('Sessione scaduta', 'Sessione scaduta. Torna alla prenotazione e riprova.', 403);
    }

    private function notFound(): Response
    {
        return $this->message('Pagina non trovata', 'Pagina non trovata.', 404);
    }

    private function message(string $title, string $text, int $status): Response
    {
        $content = '<section class="card auth-card"><h1>' . View::e($text) . '</h1><p><a href="'
            . View::e($this->basePath . '/prenota') . '">Torna alla prenotazione</a></p></section>';

        return $this->layout($title, $content, $status);
    }

    /** @param array<string,mixed> $data */
    private function render(string $template, string $title, array $data, int $status = 200): Response
    {
        return $this->layout($title, $this->view->render($template, $data), $status);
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

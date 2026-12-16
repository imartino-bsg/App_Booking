<?php

declare(strict_types=1);

namespace App\Web;

use App\Availability\DayContext;
use App\Availability\RangeMath;
use App\Availability\TimeRange;
use App\Booking\Appointment;
use App\Booking\AppointmentRepository;
use App\Booking\AppointmentService;
use App\Booking\BookingService;
use App\Booking\NotFound;
use App\Booking\OverlapConflict;
use App\Catalog\Operator;
use App\Catalog\OperatorRepository;
use App\Catalog\Service;
use App\Catalog\ServiceRepository;
use App\Clock;
use App\Customers\Customer;
use App\Customers\CustomerRepository;
use App\Http\Request;
use App\Http\Response;
use App\Notify\Kind;
use App\Notify\Notifier;
use App\Notify\WhatsAppLink;
use App\Schedule\Closure as Block;
use App\Schedule\DayContextLoader;
use App\Schedule\ScheduleRepository;
use App\Security\AdminAuth;
use App\Security\Csrf;
use App\Support\Branding;
use App\Support\DateInput;
use App\View;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Agenda del giorno del titolare: pagina (agenda.js) e API JSON per appuntamenti manuali, blocchi e
 * suggerimenti clienti. Le chiusure della tabella closures sono i "blocchi" dell'agenda.
 */
final class AdminAgendaController
{
    private const DEFAULT_RANGE = ['09:00', '19:00'];
    private const SEARCH_MIN = 2;
    private const SEARCH_LIMIT = 10;

    /**
     * @param Closure(Request):?Response $guard accesso del titolare (App::requireAdmin con Role::Owner)
     * @param Closure():void $closeSession rilascia il lock di sessione prima delle notifiche (R10)
     */
    public function __construct(
        private readonly Closure $guard,
        private readonly AdminAuth $auth,
        private readonly BookingService $booking,
        private readonly AppointmentRepository $appointments,
        private readonly ScheduleRepository $schedule,
        private readonly OperatorRepository $operators,
        private readonly ServiceRepository $services,
        private readonly CustomerRepository $customers,
        private readonly DayContextLoader $loader,
        private readonly Notifier $notifier,
        private readonly Csrf $csrf,
        private readonly View $view,
        private readonly Branding $branding,
        private readonly Clock $clock,
        private readonly string $basePath,
        private readonly Closure $closeSession,
    ) {
    }

    public function page(Request $r): Response
    {
        if ($denied = ($this->guard)($r)) {
            return $denied;
        }
        $today = $this->clock->now()->setTimezone($this->tz())->format('Y-m-d');
        $date = DateInput::day($r->query['date'] ?? null, $this->tz());
        $csrf = $this->csrf->token();
        $services = array_map(static fn (Service $s): array => [
            'id' => $s->id,
            'name' => $s->name,
            'durationMinutes' => $s->durationMinutes,
        ], $this->services->findActive());

        $content = $this->view->render('admin/agenda', [
            'date' => $date === null ? $today : $date->format('Y-m-d'),
            'today' => $today,
            'csrf' => $csrf,
            'servicesJson' => json_encode($services, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);

        return Response::html($this->view->render('layout/admin', [
            'title' => 'Agenda',
            'content' => $content,
            'adminUser' => $this->auth->current(),
            'branding' => $this->branding,
            'csrf' => $csrf,
        ]));
    }

    public function day(Request $r): Response
    {
        if ($denied = ($this->guard)($r)) {
            return $denied;
        }
        $date = DateInput::day($r->query['date'] ?? null, $this->tz());
        if ($date === null) {
            return Response::json(['error' => 'Data non valida.'], 422);
        }

        $appointments = $this->appointments->forDay($date);
        $booked = array_flip(array_map(static fn (Appointment $a): int => $a->operatorId, $appointments));
        // Gli operatori disattivati restano in agenda finché hanno appuntamenti quel giorno.
        $operators = array_values(array_filter(
            $this->operators->all(),
            static fn (Operator $o): bool => $o->active || isset($booked[$o->id])
        ));
        $context = $this->loader->load($date, array_map(static fn (Operator $o): int => (int) $o->id, $operators));
        $shifts = self::shiftsByOperator($context);
        $dayEnd = $context->date->modify('+1 day')->setTime(0, 0);

        return Response::json([
            'date' => $date->format('Y-m-d'),
            'operators' => array_map(static fn (Operator $o): array => [
                'id' => $o->id,
                'name' => $o->name,
                'breaks' => self::breaks($shifts[$o->id] ?? []),
            ], $operators),
            'range' => $this->range($context, $appointments),
            'appointments' => array_map(fn (Appointment $a): array => $this->appointmentJson($a, $shifts), $appointments),
            'blocks' => array_map(
                fn (Block $b): array => $this->blockJson($b, $context->date, $dayEnd),
                $this->schedule->closuresBetween($context->date, $dayEnd)
            ),
        ]);
    }

    public function create(Request $r): Response
    {
        if ($denied = $this->guardWrite($r)) {
            return $denied;
        }
        $input = $this->input()->appointment($r->json());
        if ($input['errors'] !== []) {
            return self::invalid($input['errors']);
        }

        ($this->closeSession)();
        try {
            $a = $this->booking->createManual($input['appointment'], $input['force']);
        } catch (OverlapConflict $e) {
            return self::conflict($e, $input['appointment']->start);
        } catch (InvalidArgumentException $e) {
            return self::rejected($e);
        }
        if ($a->sendEmails && $a->customerEmail !== null) {
            $this->notifier->notify(Kind::BookingConfirmed, $a);
        }

        return Response::json($this->single($a), 201);
    }

    public function update(Request $r): Response
    {
        if ($denied = $this->guardWrite($r)) {
            return $denied;
        }
        $id = self::id($r);
        if ($id === null) {
            return self::notFound();
        }
        $body = $r->json();
        $existing = $this->appointments->findById($id);
        if ($existing?->source === 'web') {
            // U1: telefono ed email di una prenotazione online non si modificano (BookingService li ignora comunque).
            unset($body['phone'], $body['email']);
        }
        $input = $this->input()->appointment($body, $existing);
        if ($input['errors'] !== []) {
            return self::invalid($input['errors']);
        }

        ($this->closeSession)();
        try {
            // BookingService avvisa già il cliente (ChangedBySalon): niente seconda notifica qui.
            $a = $this->booking->updateBySalon($id, $input['appointment'], $input['force']);
        } catch (NotFound) {
            return self::notFound();
        } catch (OverlapConflict $e) {
            return self::conflict($e, $input['appointment']->start);
        } catch (InvalidArgumentException $e) {
            return self::rejected($e);
        }

        return Response::json($this->single($a));
    }

    public function cancel(Request $r): Response
    {
        if ($denied = $this->guardWrite($r)) {
            return $denied;
        }
        $id = self::id($r);
        if ($id === null) {
            return self::notFound();
        }

        ($this->closeSession)();
        try {
            $this->booking->cancelBySalon($id, $this->clock->now());
        } catch (NotFound) {
            return self::notFound();
        }

        return new Response(204);
    }

    public function createBlock(Request $r): Response
    {
        if ($denied = $this->guardWrite($r)) {
            return $denied;
        }
        $input = $this->input()->block($r->json());
        if ($input['errors'] !== []) {
            return self::invalid($input['errors']);
        }
        $b = $input['block'];
        $id = $this->schedule->addClosure($b);
        $dayStart = $b->start->setTime(0, 0);

        return Response::json(
            $this->blockJson(new Block($id, $b->operatorId, $b->start, $b->end, $b->reason), $dayStart, $dayStart->modify('+1 day')),
            201
        );
    }

    public function deleteBlock(Request $r): Response
    {
        if ($denied = $this->guardWrite($r)) {
            return $denied;
        }
        $id = self::id($r);
        $block = $id === null ? null : $this->schedule->findClosure($id, $this->tz());
        if ($block !== null && self::multiDay($block)) {
            // Una chiusura su più giorni (ferie) non si toglie dall'agenda di un giorno: riaprirebbe tutto il periodo.
            return Response::json(['error' => 'Chiusura su più giorni: si modifica dalle impostazioni.'], 409);
        }
        if ($block !== null) {
            $this->schedule->deleteClosure($block->id);
        }

        return new Response(204);
    }

    public function customers(Request $r): Response
    {
        if ($denied = ($this->guard)($r)) {
            return $denied;
        }
        $q = is_string($r->query['q'] ?? null) ? trim($r->query['q']) : '';
        $found = mb_strlen($q) < self::SEARCH_MIN ? [] : $this->customers->search($q, self::SEARCH_LIMIT);

        return Response::json(['customers' => array_map(static fn (Customer $c): array => [
            'id' => $c->id,
            'name' => $c->name,
            'phone' => $c->phone,
            'email' => $c->email,
        ], $found)]);
    }

    /** Login del titolare e poi token CSRF nell'header X-CSRF-Token. */
    private function guardWrite(Request $r): ?Response
    {
        if ($denied = ($this->guard)($r)) {
            return $denied;
        }
        if (!$this->csrf->check($r->header('X-CSRF-Token'))) {
            return Response::json(['error' => 'Sessione scaduta: ricarica la pagina.'], 403);
        }

        return null;
    }

    private function input(): AgendaInput
    {
        return new AgendaInput($this->operators, $this->services, $this->tz());
    }

    /** Appuntamento appena salvato, con il controllo del turno del suo operatore. */
    private function single(Appointment $a): array
    {
        $context = $this->loader->load($a->start, [$a->operatorId]);

        return $this->appointmentJson($a, self::shiftsByOperator($context));
    }

    /** @param array<int, list<TimeRange>> $shifts */
    private function appointmentJson(Appointment $a, array $shifts): array
    {
        $range = new TimeRange($a->start, $a->end);
        $inside = false;
        foreach ($shifts[$a->operatorId] ?? [] as $shift) {
            $inside = $inside || $shift->contains($range);
        }

        return [
            'id' => $a->id,
            'operatorId' => $a->operatorId,
            'start' => $a->start->format('H:i'),
            'end' => $a->end->format('H:i'),
            'customerName' => $a->customerName,
            'phone' => $a->customerPhone,
            'email' => $a->customerEmail,
            'services' => array_map(static fn (AppointmentService $s): array => ['id' => $s->serviceId, 'name' => $s->name], $a->services),
            'source' => $a->source,
            // U1: contatti del cliente Google, in sola lettura nella scheda.
            'contactsLocked' => $a->source === 'web',
            'notes' => $a->notes,
            'sendEmails' => $a->sendEmails,
            'whatsappUrl' => WhatsAppLink::reminder($a, $this->branding->salonName()),
            'outsideShift' => !$inside,
        ];
    }

    /** Blocco ritagliato sulla giornata ("24:00" se continua oltre la mezzanotte), con le date complete in from/to. */
    private function blockJson(Block $b, DateTimeImmutable $dayStart, DateTimeImmutable $dayEnd): array
    {
        return [
            'id' => $b->id,
            'operatorId' => $b->operatorId,
            'start' => max($b->start, $dayStart)->format('H:i'),
            'end' => $b->end >= $dayEnd ? '24:00' : $b->end->format('H:i'),
            'reason' => $b->reason,
            'multiDay' => self::multiDay($b),
            'from' => $b->start->format('Y-m-d H:i'),
            'to' => $b->end->format('Y-m-d H:i'),
        ];
    }

    /** Vero se la chiusura non sta dentro un solo giorno (una giornata intera fino alla mezzanotte conta come un giorno). */
    private static function multiDay(Block $b): bool
    {
        return $b->start->format('Y-m-d') !== $b->end->modify('-1 second')->format('Y-m-d');
    }

    /**
     * Dal primo all'ultimo orario del giorno (apertura e turni), allargato agli appuntamenti che ne escono;
     * 09:00–19:00 se il salone è chiuso. Estremi arrotondati al quarto d'ora.
     * @param list<Appointment> $appointments
     * @return array{start: string, end: string}
     */
    private function range(DayContext $context, array $appointments): array
    {
        $ranges = $context->opening;
        foreach ($context->operators as $op) {
            array_push($ranges, ...$op->shifts);
        }
        if ($ranges === []) {
            [$start, $end] = self::DEFAULT_RANGE;
            $first = $context->date->modify($start);
            $last = $context->date->modify($end);
        } else {
            $first = min(array_map(static fn (TimeRange $t) => $t->start, $ranges));
            $last = max(array_map(static fn (TimeRange $t) => $t->end, $ranges));
        }
        foreach ($appointments as $a) {
            $first = min($first, $a->start);
            $last = max($last, $a->end);
        }
        $dayEnd = $context->date->modify('+1 day')->setTime(0, 0);
        $startMin = intdiv((int) $first->format('G') * 60 + (int) $first->format('i'), 15) * 15;
        $endMin = $last >= $dayEnd ? 1440 : (int) ceil(((int) $last->format('G') * 60 + (int) $last->format('i')) / 15) * 15;

        return ['start' => self::hhmm($startMin), 'end' => self::hhmm($endMin)];
    }

    /** @return array<int, list<TimeRange>> */
    private static function shiftsByOperator(DayContext $context): array
    {
        $out = [];
        foreach ($context->operators as $op) {
            $out[$op->operatorId] = RangeMath::normalize($op->shifts);
        }

        return $out;
    }

    /**
     * Pause tra due fasce di lavoro dello stesso giorno (es. pranzo), che agenda.js ombreggia.
     * @param list<TimeRange> $shifts già ordinate e unite (RangeMath::normalize)
     * @return list<array{start: string, end: string}>
     */
    private static function breaks(array $shifts): array
    {
        $out = [];
        for ($i = 1, $n = count($shifts); $i < $n; $i++) {
            $out[] = ['start' => $shifts[$i - 1]->end->format('H:i'), 'end' => $shifts[$i]->start->format('H:i')];
        }

        return $out;
    }

    private static function hhmm(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    private static function id(Request $r): ?int
    {
        $raw = $r->params['id'] ?? '';

        return preg_match('/^[1-9]\d{0,9}$/', $raw) === 1 ? (int) $raw : null;
    }

    /** @param array<string,string> $errors */
    private static function invalid(array $errors): Response
    {
        return Response::json(['errors' => $errors], 422);
    }

    /**
     * 409 con gli appuntamenti sovrapposti e i blocchi/chiusure toccati. Le ore di un blocco sono ritagliate sui
     * giorni dell'appuntamento ("24:00" se continua oltre); from/to danno le date complete, come in /admin/api/day,
     * sia per i blocchi sia per gli appuntamenti.
     */
    private static function conflict(OverlapConflict $e, DateTimeImmutable $start): Response
    {
        $windowStart = ($e->range?->start ?? $start)->setTime(0, 0);
        $last = $e->range === null ? $start : $e->range->end->modify('-1 second');
        $windowEnd = $last->modify('+1 day')->setTime(0, 0);

        return Response::json([
            'conflicts' => array_map(static fn (Appointment $a): array => [
                'id' => $a->id,
                'customerName' => $a->customerName,
                'start' => $a->start->format('H:i'),
                'end' => $a->end->format('H:i'),
                'from' => $a->start->format('Y-m-d H:i'),
                'to' => $a->end->format('Y-m-d H:i'),
            ], $e->conflicts),
            'blocks' => array_map(static fn (Block $b): array => [
                'id' => $b->id,
                'start' => max($b->start, $windowStart)->format('H:i'),
                'end' => $b->end >= $windowEnd ? '24:00' : $b->end->format('H:i'),
                'reason' => $b->reason,
                'from' => $b->start->format('Y-m-d H:i'),
                'to' => $b->end->format('Y-m-d H:i'),
            ], $e->blocks),
        ], 409);
    }

    /** Dati rifiutati dal dominio dopo la validazione (corsa con una modifica del catalogo): mai il messaggio interno. */
    private static function rejected(InvalidArgumentException $e): Response
    {
        error_log('Agenda: appuntamento rifiutato: ' . $e->getMessage());

        return self::invalid(['form' => 'Dati non validi, ricarica la pagina e riprova.']);
    }

    private static function notFound(): Response
    {
        return Response::json(['error' => 'Appuntamento non trovato.'], 404);
    }

    private function tz(): DateTimeZone
    {
        return $this->clock->now()->getTimezone();
    }
}

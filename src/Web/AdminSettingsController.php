<?php

declare(strict_types=1);

namespace App\Web;

use App\Catalog\Operator;
use App\Catalog\OperatorRepository;
use App\Catalog\Service;
use App\Catalog\ServiceRepository;
use App\Catalog\WeeklyRange;
use App\Clock;
use App\Config\Settings;
use App\Db\Database;
use App\Http\Request;
use App\Http\Response;
use App\Schedule\Closure as Absence;
use App\Schedule\ScheduleRepository;
use App\Security\AdminAuth;
use App\Security\Csrf;
use App\Security\Session;
use App\Support\Branding;
use App\Support\Uploads;
use App\View;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Impostazioni del titolare: servizi, operatori, orari, chiusure, regole, vetrina. Form classici con CSRF;
 * ogni form valida tutto prima di salvare qualcosa (tutto o niente) e, se non passa, torna con 422 e i
 * messaggi accanto ai campi.
 */
final class AdminSettingsController
{
    private const FLASH = 'settings';
    private const SAVED = 'Modifiche salvate.';
    private const MAX_RANGES = 3;
    private const WEEKDAYS = [1 => 'Lunedì', 2 => 'Martedì', 3 => 'Mercoledì', 4 => 'Giovedì', 5 => 'Venerdì', 6 => 'Sabato', 7 => 'Domenica'];
    private const GRIDS = [5, 10, 15, 20, 30, 60];
    private const SHOWCASE_LINE_FIELDS = ['salon_address', 'salon_phone', 'salon_whatsapp', 'legal_name', 'vat_number'];
    private const MSG_RANGE_END = "L'orario di fine deve essere dopo l'inizio.";
    private const MSG_OVERLAP = 'Le fasce dello stesso giorno si sovrappongono.';
    private const MSG_OUTSIDE = 'Il turno deve stare dentro gli orari del salone.';

    /**
     * @param Closure(Request):?Response $guard accesso del titolare (App::requireAdmin con Role::Owner)
     */
    public function __construct(
        private readonly Closure $guard,
        private readonly AdminAuth $auth,
        private readonly Csrf $csrf,
        private readonly Session $session,
        private readonly View $view,
        private readonly Branding $branding,
        private readonly Settings $settings,
        private readonly ServiceRepository $services,
        private readonly OperatorRepository $operators,
        private readonly ScheduleRepository $schedule,
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly Uploads $uploads,
        private readonly string $timezone,
        private readonly string $basePath,
    ) {
    }

    public function show(Request $r, string $section): Response
    {
        if ($denied = ($this->guard)($r)) {
            return $denied;
        }

        return $this->render($section, ['flash' => $this->session->flash(self::FLASH)]);
    }

    public function save(Request $r, string $section): Response
    {
        if ($denied = ($this->guard)($r)) {
            return $denied;
        }
        if (!$this->csrf->check(is_string($r->body['_csrf'] ?? null) ? $r->body['_csrf'] : null)) {
            return Response::html('Sessione scaduta. Riprova.', 403);
        }

        $result = match ($section) {
            'servizi' => $this->saveService($r),
            'operatori' => $this->saveOperator($r),
            'orari' => $this->saveHours($r),
            'chiusure' => $this->saveClosure($r),
            'regole' => $this->saveRules($r),
            'vetrina' => $this->saveShowcase($r),
        };
        if ($result === null) {
            return Response::html('Richiesta non valida', 400);
        }
        if ($result['errors'] === []) {
            $this->session->flash(self::FLASH, self::SAVED);

            return Response::redirect($this->basePath . '/admin/impostazioni/' . $section);
        }

        return $this->render($section, ['form' => $result], 422);
    }

    // ---------- servizi ----------

    /** @return array{key:string, errors:array<string,string>, old:array<string,mixed>}|null */
    private function saveService(Request $r): ?array
    {
        $action = $r->string('action');
        $id = self::intId($r->body['id'] ?? null);
        if ($action === 'activate' || $action === 'deactivate') {
            if ($id === null || $this->services->findByIds([$id]) === []) {
                return null;
            }
            $this->services->setActive($id, $action === 'activate');

            return self::ok();
        }
        if ($action !== 'save') {
            return null;
        }
        $current = null;
        if ($id !== null) {
            $current = $this->services->findByIds([$id])[$id] ?? null;
            if ($current === null) {
                return null;
            }
        }

        $old = [
            'category' => trim($r->string('category')),
            'name' => trim($r->string('name')),
            'duration' => trim($r->string('duration')),
            'price' => trim($r->string('price')),
        ];
        $errors = [];
        if ($old['name'] === '') {
            $errors['name'] = 'Inserisci il nome.';
        } elseif (mb_strlen($old['name']) > 120) {
            $errors['name'] = 'Il nome può avere al massimo 120 caratteri.';
        }
        if (mb_strlen($old['category']) > 80) {
            $errors['category'] = 'La categoria può avere al massimo 80 caratteri.';
        }
        $duration = ctype_digit($old['duration']) ? (int) $old['duration'] : 0;
        if ($duration < 5 || $duration > 480 || $duration % 5 !== 0) {
            $errors['duration'] = 'La durata deve essere tra 5 e 480 minuti, a passi di 5.';
        }
        $price = null;
        if ($old['price'] !== '') {
            $normalized = str_replace(',', '.', $old['price']);
            if (preg_match('/^\d{1,7}(\.\d{1,2})?$/', $normalized) !== 1) {
                $errors['price'] = 'Il prezzo deve essere vuoto o maggiore o uguale a zero.';
            } else {
                $price = (int) round((float) $normalized * 100);
            }
        }
        if ($errors !== []) {
            return ['key' => $id === null ? 'new' : (string) $id, 'errors' => $errors, 'old' => $old];
        }

        $this->services->save(new Service(
            $id,
            $old['category'],
            $old['name'],
            $duration,
            $price,
            $current?->active ?? true,
            $current?->sortOrder ?? $this->nextSortOrder(array_map(static fn (Service $s): int => $s->sortOrder, $this->services->all())),
        ));

        return self::ok();
    }

    // ---------- operatori ----------

    /** @return array{key:string, errors:array<string,string>, old:array<string,mixed>}|null */
    private function saveOperator(Request $r): ?array
    {
        $action = $r->string('action');
        $id = self::intId($r->body['id'] ?? null);
        if ($action === 'activate' || $action === 'deactivate') {
            if ($id === null || $this->operators->findById($id) === null) {
                return null;
            }
            $this->operators->setActive($id, $action === 'activate');

            return self::ok();
        }
        if ($action === 'remove_photo') {
            $current = $id === null ? null : $this->operators->findById($id);
            if ($current === null) {
                return null;
            }
            $this->db->exec('UPDATE operators SET photo = NULL WHERE id = ?', [$id]);
            $this->uploads->delete($current->photo);

            return self::ok();
        }
        if ($action !== 'save') {
            return null;
        }
        $current = null;
        if ($id !== null) {
            $current = $this->operators->findById($id);
            if ($current === null) {
                return null;
            }
        }

        $known = array_map(static fn (Service $s): int => (int) $s->id, $this->services->all());
        $postedServices = is_array($r->body['services'] ?? null) ? $r->body['services'] : [];
        $serviceIds = array_values(array_unique(array_filter(
            array_map('intval', $postedServices),
            static fn (int $s): bool => in_array($s, $known, true)
        )));
        $name = trim($r->string('name'));
        $postedShifts = is_array($r->body['shifts'] ?? null) ? $r->body['shifts'] : [];
        $old = ['name' => $name, 'services' => $serviceIds, 'shifts' => $postedShifts];

        $errors = [];
        if ($name === '') {
            $errors['name'] = 'Inserisci il nome.';
        } elseif (mb_strlen($name) > 80) {
            $errors['name'] = 'Il nome può avere al massimo 80 caratteri.';
        }
        if ($serviceIds === []) {
            $errors['services'] = 'Scegli almeno un servizio.';
        }
        $opening = self::byWeekday(self::merged($this->schedule->openingHours()));
        $shifts = [];
        foreach (array_keys(self::WEEKDAYS) as $wd) {
            [$ranges, $error] = $this->parseRanges($wd, $postedShifts[$wd] ?? []);
            if ($error === null) {
                foreach ($ranges as $range) {
                    if (!self::fitsIn($range, $opening[$wd] ?? [])) {
                        $error = self::MSG_OUTSIDE;
                        break;
                    }
                }
            }
            if ($error !== null) {
                $errors['shift' . $wd] = $error;
            }
            $shifts = array_merge($shifts, $ranges);
        }

        $photo = $current?->photo;
        $upload = $r->files['photo'] ?? null;
        if ($errors === [] && self::hasUpload($upload)) {
            try {
                $photo = $this->uploads->store($upload);
            } catch (InvalidArgumentException $e) {
                $errors['photo'] = $e->getMessage();
            }
        } elseif ($errors !== [] && self::hasUpload($upload)) {
            $old['photoLost'] = true;
        }
        if ($errors !== []) {
            return ['key' => $id === null ? 'new' : (string) $id, 'errors' => $errors, 'old' => $old];
        }

        $this->db->transaction(function () use ($id, $name, $photo, $serviceIds, $shifts, $current): void {
            $saved = $this->operators->save(new Operator(
                $id,
                $name,
                $photo,
                $current?->active ?? true,
                $current?->sortOrder ?? $this->nextSortOrder(array_map(static fn (Operator $o): int => $o->sortOrder, $this->operators->all())),
                $serviceIds,
            ));
            $this->operators->saveShifts($saved, $shifts);
        });
        if ($current?->photo !== null && $current->photo !== $photo) {
            $this->uploads->delete($current->photo); // foto sostituita: dopo il commit
        }

        return self::ok();
    }

    // ---------- orari del salone ----------

    /** @return array{key:string, errors:array<string,string>, old:array<string,mixed>}|null */
    private function saveHours(Request $r): ?array
    {
        $wd = self::intId($r->body['weekday'] ?? null);
        if ($wd === null || !isset(self::WEEKDAYS[$wd])) {
            return null; // campo nascosto manomesso
        }
        $posted = $r->body['ranges'] ?? [];
        [$ranges, $error] = $this->parseRanges($wd, $posted);
        if ($error !== null) {
            return ['key' => (string) $wd, 'errors' => ['ranges' => $error], 'old' => ['ranges' => $posted]];
        }

        $this->db->transaction(function () use ($wd, $ranges): void {
            // Lettura e scrittura nella stessa transazione, con le righe bloccate: due salvataggi di giorni diversi
            // fatti insieme non si cancellano a vicenda.
            $this->db->all('SELECT id FROM opening_hours FOR UPDATE');
            $others = array_values(array_filter($this->schedule->openingHours(), static fn (WeeklyRange $w): bool => $w->weekday !== $wd));
            $this->schedule->saveOpeningHours(array_merge($others, $ranges));
        });

        return self::ok();
    }

    // ---------- chiusure ----------

    /** @return array{key:string, errors:array<string,string>, old:array<string,mixed>}|null */
    private function saveClosure(Request $r): ?array
    {
        $action = $r->string('action');
        if ($action === 'delete') {
            $id = self::intId($r->body['id'] ?? null);
            if ($id === null) {
                return null;
            }
            $this->schedule->deleteClosure($id);

            return self::ok();
        }
        if ($action !== 'add') {
            return null;
        }

        $old = [
            'operator_id' => trim($r->string('operator_id')),
            'start' => trim($r->string('start')),
            'end' => trim($r->string('end')),
            'reason' => trim($r->string('reason')),
        ];
        $errors = [];
        $tz = new DateTimeZone($this->timezone);
        $start = self::dateTime($old['start'], $tz);
        $end = self::dateTime($old['end'], $tz);
        if ($start === null || $end === null) {
            $errors['start'] = 'Indica data e ora di inizio e di fine.';
        } elseif ($end <= $start) {
            $errors['end'] = "La fine deve essere dopo l'inizio.";
        }
        $operatorId = null;
        if ($old['operator_id'] !== '') {
            $operatorId = self::intId($old['operator_id']);
            if ($operatorId === null || $this->operators->findById($operatorId) === null) {
                $errors['operator_id'] = 'Operatore non valido.';
            }
        }
        if (mb_strlen($old['reason']) > 160) {
            $errors['reason'] = 'Il motivo può avere al massimo 160 caratteri.';
        }
        if ($errors !== []) {
            return ['key' => 'new', 'errors' => $errors, 'old' => $old];
        }

        $this->schedule->addClosure(new Absence(null, $operatorId, $start, $end, $old['reason'] === '' ? null : $old['reason']));

        return self::ok();
    }

    // ---------- regole ----------

    /** @return array{key:string, errors:array<string,string>, old:array<string,mixed>}|null */
    private function saveRules(Request $r): ?array
    {
        $rules = [
            'grid_minutes' => [self::GRIDS, 'La griglia deve essere 5, 10, 15, 20, 30 o 60 minuti.'],
            'min_notice_minutes' => [[0, 2880], "L'anticipo minimo deve essere tra 0 e 2880 minuti."],
            'max_window_days' => [[1, 365], 'La finestra deve essere tra 1 e 365 giorni.'],
            'cancel_deadline_hours' => [[0, 168], 'La disdetta deve essere tra 0 e 168 ore prima.'],
            'reminder_hours' => [[1, 72], 'Il promemoria deve essere tra 1 e 72 ore prima.'],
        ];
        $old = [];
        $errors = [];
        foreach ($rules as $name => [$allowed, $message]) {
            $raw = trim($r->string($name));
            $old[$name] = $raw;
            $n = ctype_digit($raw) && strlen($raw) <= 6 ? (int) $raw : -1;
            $valid = $name === 'grid_minutes' ? in_array($n, $allowed, true) : ($n >= $allowed[0] && $n <= $allowed[1]);
            if (!$valid) {
                $errors[$name] = $message;
            }
        }
        if ($errors !== []) {
            return ['key' => 'rules', 'errors' => $errors, 'old' => $old];
        }
        $this->db->transaction(function () use ($old): void {
            foreach ($old as $name => $value) {
                $this->settings->set($name, (string) (int) $value);
            }
        });

        return self::ok();
    }

    // ---------- vetrina ----------

    /** @return array{key:string, errors:array<string,string>, old:array<string,mixed>}|null */
    private function saveShowcase(Request $r): ?array
    {
        if ($r->string('action') === 'remove_photo') {
            $old = (string) $this->settings->fresh('hero_photo');
            $this->settings->set('hero_photo', '');
            $this->uploads->delete($old);

            return self::ok();
        }
        $fields = array_merge(['salon_description', 'salon_email', 'instagram_url'], self::SHOWCASE_LINE_FIELDS);
        $old = [];
        foreach ($fields as $f) {
            $old[$f] = trim($r->string($f));
        }
        $errors = [];
        if (mb_strlen($old['salon_description']) > 1000) {
            $errors['salon_description'] = 'La descrizione può avere al massimo 1000 caratteri.';
        }
        foreach (self::SHOWCASE_LINE_FIELDS as $f) {
            if (mb_strlen($old[$f]) > 190) {
                $errors[$f] = 'Il testo può avere al massimo 190 caratteri.';
            }
        }
        if ($old['salon_email'] !== '' && filter_var($old['salon_email'], FILTER_VALIDATE_EMAIL) === false) {
            $errors['salon_email'] = 'Email non valida.';
        }
        if ($old['instagram_url'] !== '' && (!str_starts_with($old['instagram_url'], 'https://') || mb_strlen($old['instagram_url']) > 190)) {
            $errors['instagram_url'] = 'Il link deve iniziare con https://.';
        }
        $photo = null;
        $upload = $r->files['hero_photo'] ?? null;
        if ($errors === [] && self::hasUpload($upload)) {
            try {
                $photo = $this->uploads->store($upload);
            } catch (InvalidArgumentException $e) {
                $errors['hero_photo'] = $e->getMessage();
            }
        }
        if ($errors !== []) {
            return ['key' => 'showcase', 'errors' => $errors, 'old' => $old];
        }

        $previous = $photo === null ? '' : (string) $this->settings->fresh('hero_photo');
        $this->db->transaction(function () use ($old, $photo): void {
            foreach ($old as $name => $value) {
                $this->settings->set($name, $value);
            }
            if ($photo !== null) {
                $this->settings->set('hero_photo', $photo);
            }
        });
        if ($previous !== '' && $previous !== $photo) {
            $this->uploads->delete($previous); // foto sostituita: dopo il commit
        }

        return self::ok();
    }

    // ---------- pagine ----------

    /** @param array<string,mixed> $extra flash e form con errori */
    private function render(string $section, array $extra, int $status = 200): Response
    {
        $template = [
            'servizi' => 'services', 'operatori' => 'operators', 'orari' => 'hours',
            'chiusure' => 'closures', 'regole' => 'rules', 'vetrina' => 'showcase',
        ][$section] ?? null;
        if ($template === null) {
            return Response::html('Non trovato', 404);
        }
        $csrf = $this->csrf->token();
        $data = $extra + ['flash' => null, 'form' => ['key' => '', 'errors' => [], 'old' => []]];
        $data += match ($section) {
            'servizi' => ['services' => $this->services->all()],
            'operatori' => [
                'operators' => $this->operators->all(),
                'services' => $this->services->all(),
                'shifts' => $this->shiftsByOperator(),
                'opening' => self::byWeekday($this->schedule->openingHours()),
            ],
            'orari' => ['opening' => self::byWeekday($this->schedule->openingHours())],
            'chiusure' => $this->closuresData(),
            'regole' => ['values' => [
                'grid_minutes' => $this->settings->get('grid_minutes'),
                'min_notice_minutes' => $this->settings->get('min_notice_minutes'),
                'max_window_days' => $this->settings->get('max_window_days'),
                'cancel_deadline_hours' => $this->settings->get('cancel_deadline_hours'),
                'reminder_hours' => $this->settings->get('reminder_hours'),
            ], 'grids' => self::GRIDS],
            'vetrina' => ['values' => $this->settings->all()],
        };
        $titles = [
            'servizi' => 'Servizi', 'operatori' => 'Operatori', 'orari' => 'Orari del salone',
            'chiusure' => 'Chiusure', 'regole' => 'Regole di prenotazione', 'vetrina' => 'Vetrina',
        ];
        $content = $this->view->render('admin/settings/' . $template, $data + [
            'csrf' => $csrf,
            'title' => $titles[$section],
            'weekdays' => self::WEEKDAYS,
            'maxRanges' => self::MAX_RANGES,
        ]);

        return Response::html($this->view->render('layout/admin', [
            'title' => $titles[$section],
            'content' => $content,
            'adminUser' => $this->auth->current(),
            'branding' => $this->branding,
            'csrf' => $csrf,
            'active' => $section,
        ]), $status);
    }

    /** @return array<string,mixed> */
    private function closuresData(): array
    {
        $now = $this->clock->now()->setTimezone(new DateTimeZone($this->timezone));
        $names = [];
        foreach ($this->operators->all() as $o) {
            $names[(int) $o->id] = $o->name;
        }

        // Tutte le chiusure non ancora finite, anche quelle in corso e quelle su più giorni.
        return [
            'closures' => $this->schedule->closuresBetween($now, $now->modify('+50 years')),
            'operatorNames' => $names,
        ];
    }

    /** @return array<int, array<int, list<WeeklyRange>>> operatore => giorno => fasce */
    private function shiftsByOperator(): array
    {
        $out = [];
        foreach ($this->operators->all() as $o) {
            $out[(int) $o->id] = self::byWeekday($this->operators->shifts((int) $o->id));
        }

        return $out;
    }

    // ---------- utilità ----------

    /** @return array{key:string, errors:array<string,string>, old:array<string,mixed>} */
    private static function ok(): array
    {
        return ['key' => '', 'errors' => [], 'old' => []];
    }

    private static function intId(mixed $v): ?int
    {
        return is_string($v) && ctype_digit($v) && strlen($v) <= 9 && (int) $v > 0 ? (int) $v : null;
    }

    private static function hasUpload(mixed $file): bool
    {
        return is_array($file) && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    }

    /** @param array<int> $orders */
    private function nextSortOrder(array $orders): int
    {
        return $orders === [] ? 1 : max($orders) + 1;
    }

    private static function dateTime(string $s, DateTimeZone $tz): ?DateTimeImmutable
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})$/', $s, $m) !== 1) {
            return null;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $m[1] . ' ' . $m[2], $tz);

        return $d !== false && $d->format('Y-m-d H:i') === $m[1] . ' ' . $m[2] ? $d : null;
    }

    /**
     * @param array<WeeklyRange> $ranges
     * @return array<int, list<WeeklyRange>>
     */
    private static function byWeekday(array $ranges): array
    {
        $out = [];
        foreach ($ranges as $range) {
            $out[$range->weekday][] = $range;
        }

        return $out;
    }

    /**
     * Fasce del salone dello stesso giorno che si toccano (09–13 e 13–19) unite in una (09–19): un turno può
     * attraversare il punto di contatto.
     * @param array<WeeklyRange> $ranges
     * @return list<WeeklyRange>
     */
    private static function merged(array $ranges): array
    {
        usort($ranges, static fn (WeeklyRange $a, WeeklyRange $b): int => [$a->weekday, $a->start] <=> [$b->weekday, $b->start]);
        $out = [];
        foreach ($ranges as $r) {
            $last = $out === [] ? null : $out[count($out) - 1];
            if ($last !== null && $last->weekday === $r->weekday && $r->start <= $last->end) {
                $out[count($out) - 1] = new WeeklyRange($r->weekday, $last->start, max($last->end, $r->end));
                continue;
            }
            $out[] = $r;
        }

        return $out;
    }

    /** @param list<WeeklyRange> $container */
    private static function fitsIn(WeeklyRange $range, array $container): bool
    {
        foreach ($container as $c) {
            if ($range->start >= $c->start && $range->end <= $c->end) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fasce HH:MM di un giorno (le righe vuote contano come non usate), ordinate per inizio.
     * @return array{0:list<WeeklyRange>, 1:?string} fasce e primo errore
     */
    private function parseRanges(int $weekday, mixed $input): array
    {
        $ranges = [];
        $rows = is_array($input) ? array_values($input) : [];
        foreach ($rows as $row) {
            $start = is_array($row) && is_string($row['start'] ?? null) ? trim($row['start']) : '';
            $end = is_array($row) && is_string($row['end'] ?? null) ? trim($row['end']) : '';
            if ($start === '' && $end === '') {
                continue;
            }
            $time = '/^([01]\d|2[0-3]):[0-5]\d$/';
            if (preg_match($time, $start) !== 1 || preg_match($time, $end) !== 1) {
                return [[], 'Orario non valido: usa il formato HH:MM.'];
            }
            if ($end <= $start) {
                return [[], self::MSG_RANGE_END];
            }
            $ranges[] = new WeeklyRange($weekday, $start, $end);
        }
        if (count($ranges) > self::MAX_RANGES) {
            return [[], 'Al massimo 3 fasce per giorno.'];
        }
        usort($ranges, static fn (WeeklyRange $a, WeeklyRange $b): int => strcmp($a->start, $b->start));
        for ($i = 1; $i < count($ranges); $i++) {
            if ($ranges[$i]->start < $ranges[$i - 1]->end) {
                return [[], self::MSG_OVERLAP];
            }
        }

        return [$ranges, null];
    }
}

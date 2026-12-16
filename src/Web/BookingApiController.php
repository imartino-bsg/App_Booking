<?php

declare(strict_types=1);

namespace App\Web;

use App\Availability\AvailabilityCalculator;
use App\Availability\Rules;
use App\Availability\Slot;
use App\Catalog\Operator;
use App\Catalog\OperatorRepository;
use App\Catalog\Service;
use App\Catalog\ServiceRepository;
use App\Clock;
use App\Config\Settings;
use App\Http\Request;
use App\Http\Response;
use App\Schedule\DayContextLoader;
use DateTimeImmutable;
use DateTimeZone;

/** API pubbliche del percorso di prenotazione: catalogo, giorni disponibili, orari di un giorno. */
final class BookingApiController
{
    private const DEFAULT_DAYS = 14;
    private const MAX_DAYS = 31;

    public function __construct(
        private readonly ServiceRepository $services,
        private readonly OperatorRepository $operators,
        private readonly CatalogSelection $selection,
        private readonly DayContextLoader $loader,
        private readonly AvailabilityCalculator $calculator,
        private readonly Settings $settings,
        private readonly Clock $clock,
        private readonly string $basePath,
    ) {
    }

    public function catalog(Request $r): Response
    {
        $services = $this->services->findActive();
        $activeIds = array_map(static fn (Service $s): int => (int) $s->id, $services);

        return Response::json([
            'services' => array_map(static fn (Service $s): array => [
                'id' => $s->id,
                'category' => $s->category,
                'name' => $s->name,
                'durationMinutes' => $s->durationMinutes,
                'priceFrom' => $s->priceFromCents === null ? null : (int) round($s->priceFromCents / 100),
                // Il widget somma i centesimi, così il totale coincide con vetrina e pagina di conferma.
                'priceFromCents' => $s->priceFromCents,
            ], $services),
            'operators' => array_map(fn (Operator $o): array => [
                'id' => $o->id,
                'name' => $o->name,
                'photo' => $o->photo === null || $o->photo === '' ? null : $this->basePath . '/media/' . rawurlencode($o->photo),
                'serviceIds' => array_values(array_filter(
                    $activeIds,
                    static fn (int $id): bool => in_array($id, $o->serviceIds, true)
                )),
            ], $this->operators->findActive()),
        ]);
    }

    public function days(Request $r): Response
    {
        $sel = $this->selectionFrom($r);
        if ($sel === null) {
            return self::error('Servizi o operatore non validi.');
        }
        $from = self::date($r->query['from'] ?? null, $this->tz());
        if ($from === null) {
            return self::error('Data non valida.');
        }
        $count = $r->query['days'] ?? (string) self::DEFAULT_DAYS;
        if (!is_string($count) || preg_match('/^\d{1,3}$/', $count) !== 1 || (int) $count < 1) {
            return self::error('Numero di giorni non valido.');
        }
        $count = min((int) $count, self::MAX_DAYS);

        $rules = Rules::fromSettings($this->settings);
        $now = $this->clock->now();
        $first = $now->setTimezone($this->tz())->format('Y-m-d');
        $last = $now->setTimezone($this->tz())->setTime(0, 0)->modify('+' . $rules->maxWindowDays . ' days')->format('Y-m-d');
        $minutes = CatalogSelection::totalMinutes($sel['services']);

        // Tutte le giornate con un numero fisso di query, non una tornata di query per giorno.
        $contexts = $sel['candidateIds'] === [] ? [] : $this->loader->loadRange($from, $count, $sel['candidateIds']);
        $days = [];
        for ($i = 0; $i < $count; $i++) {
            $key = $from->modify('+' . $i . ' days')->format('Y-m-d');
            $available = $key >= $first && $key <= $last && isset($contexts[$i])
                && $this->calculator->slotsFor($contexts[$i], $minutes, $rules, $now) !== [];
            $days[] = ['date' => $key, 'available' => $available];
        }

        return Response::json(['days' => $days]);
    }

    public function slots(Request $r): Response
    {
        $sel = $this->selectionFrom($r);
        if ($sel === null) {
            return self::error('Servizi o operatore non validi.');
        }
        $date = self::date($r->query['date'] ?? null, $this->tz());
        if ($date === null) {
            return self::error('Data non valida.');
        }
        $slots = $this->slotsFor($date, $sel['candidateIds'], CatalogSelection::totalMinutes($sel['services']));

        return Response::json(['slots' => array_map(static fn (Slot $s): array => [
            'start' => $s->start->format('H:i'),
            'end' => $s->end->format('H:i'),
        ], $slots)]);
    }

    /** Data YYYY-MM-DD valida alla mezzanotte del fuso del salone, altrimenti null. */
    public static function date(mixed $raw, DateTimeZone $tz): ?DateTimeImmutable
    {
        if (!is_string($raw) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) !== 1) {
            return null;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $tz);

        return $d !== false && $d->format('Y-m-d') === $raw ? $d : null;
    }

    /** @param list<int> $operatorIds @return array<Slot> */
    private function slotsFor(DateTimeImmutable $date, array $operatorIds, int $minutes): array
    {
        return $this->freeSlots($date, $operatorIds, $minutes, Rules::fromSettings($this->settings), $this->clock->now());
    }

    /** @param list<int> $operatorIds @return array<Slot> */
    private function freeSlots(DateTimeImmutable $date, array $operatorIds, int $minutes, Rules $rules, DateTimeImmutable $now): array
    {
        if ($operatorIds === []) {
            return [];
        }

        return $this->calculator->slotsFor($this->loader->load($date, $operatorIds), $minutes, $rules, $now);
    }

    /** @return array{services: list<Service>, operatorId: ?int, candidateIds: list<int>}|null */
    private function selectionFrom(Request $r): ?array
    {
        $services = $r->query['services'] ?? null;
        if (!is_string($services) || $services === '') {
            return null;
        }

        return $this->selection->resolve(explode(',', $services), $r->query['operator'] ?? null);
    }

    private function tz(): DateTimeZone
    {
        return $this->clock->now()->getTimezone();
    }

    private static function error(string $message): Response
    {
        return Response::json(['error' => $message], 422);
    }
}

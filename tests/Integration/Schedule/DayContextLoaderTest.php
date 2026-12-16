<?php

declare(strict_types=1);

namespace Tests\Integration\Schedule;

use App\Availability\TimeRange;
use App\Booking\AppointmentRepository;
use App\Catalog\Operator;
use App\Catalog\OperatorRepository;
use App\Catalog\WeeklyRange;
use App\Schedule\Closure;
use App\Schedule\DayContextLoader;
use App\Schedule\ScheduleRepository;
use DateTimeImmutable;
use DateTimeZone;
use App\Availability\DayContext;
use App\Db\Database;
use Tests\Support\CountingPdo;
use Tests\Support\DbTestCase;

final class DayContextLoaderTest extends DbTestCase
{
    private OperatorRepository $operators;
    private ScheduleRepository $schedule;
    private DayContextLoader $loader;
    private DateTimeZone $tz;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tz = new DateTimeZone('Europe/Rome');
        $this->operators = new OperatorRepository(self::$db);
        $this->schedule = new ScheduleRepository(self::$db);
        $this->loader = new DayContextLoader($this->operators, $this->schedule, new AppointmentRepository(self::$db), 'Europe/Rome');
    }

    private function at(string $s): DateTimeImmutable
    {
        return new DateTimeImmutable($s, $this->tz);
    }

    private function operator(string $name = 'Giulia', int $order = 0): int
    {
        return $this->operators->save(new Operator(null, $name, null, true, $order, []));
    }

    private function appointment(int $op, string $start, string $end, string $status = 'confirmed'): int
    {
        return self::$db->insert('appointments', [
            'operator_id' => $op, 'customer_name' => 'Anna', 'start_at' => $start, 'end_at' => $end,
            'source' => 'manual', 'status' => $status, 'created_at' => '2026-12-01 10:00:00',
        ]);
    }

    private function fmt(TimeRange $r): string
    {
        return $r->start->format('Y-m-d H:i') . '/' . $r->end->format('Y-m-d H:i');
    }

    public function test_loader_maps_iso_weekday_shifts(): void
    {
        $op = $this->operator();
        $this->operators->saveShifts($op, [new WeeklyRange(3, '09:00', '13:00'), new WeeklyRange(3, '14:00', '18:00')]);
        $this->schedule->saveOpeningHours([new WeeklyRange(3, '09:00', '19:00')]);

        $wed = $this->loader->load($this->at('2026-12-16 15:30'), [$op]);
        $this->assertSame('2026-12-16 00:00', $wed->date->format('Y-m-d H:i'));
        $this->assertSame(['2026-12-16 09:00/2026-12-16 19:00'], array_map([$this, 'fmt'], $wed->opening));
        $this->assertSame(
            ['2026-12-16 09:00/2026-12-16 13:00', '2026-12-16 14:00/2026-12-16 18:00'],
            array_map([$this, 'fmt'], $wed->operators[0]->shifts)
        );

        $thu = $this->loader->load($this->at('2026-12-17'), [$op]);
        $this->assertSame([], $thu->opening);
        $this->assertSame([], $thu->operators[0]->shifts);
    }

    public function test_loader_returns_only_requested_operators_in_sort_order(): void
    {
        $b = $this->operator('B', 2);
        $a = $this->operator('A', 1);
        $this->operator('C', 3);
        $ctx = $this->loader->load($this->at('2026-12-16'), [$b, $a]);
        $this->assertSame([$a, $b], array_map(fn ($d) => $d->operatorId, $ctx->operators));
    }

    public function test_loader_clips_multi_day_closure_to_the_day(): void
    {
        $this->schedule->addClosure(new Closure(null, null, $this->at('2026-12-24 00:00'), $this->at('2026-12-27 00:00'), 'Natale'));
        $ctx = $this->loader->load($this->at('2026-12-25'), []);
        $this->assertSame(['2026-12-25 00:00/2026-12-26 00:00'], array_map([$this, 'fmt'], $ctx->salonClosures));

        $this->assertCount(1, $this->loader->load($this->at('2026-12-26'), [])->salonClosures);
        $this->assertSame([], $this->loader->load($this->at('2026-12-27'), [])->salonClosures);
        $this->assertSame([], $this->loader->load($this->at('2026-12-23'), [])->salonClosures);
    }

    public function test_loader_puts_operator_closure_in_busy(): void
    {
        $a = $this->operator('A', 1);
        $b = $this->operator('B', 2);
        $this->schedule->addClosure(new Closure(null, $a, $this->at('2026-12-15 12:00'), $this->at('2026-12-16 10:00'), 'Ferie'));

        $ctx = $this->loader->load($this->at('2026-12-16'), [$a, $b]);
        $this->assertSame([], $ctx->salonClosures);
        $this->assertSame(['2026-12-16 00:00/2026-12-16 10:00'], array_map([$this, 'fmt'], $ctx->operators[0]->busy));
        $this->assertSame([], $ctx->operators[1]->busy);
        $this->assertSame(0, $ctx->operators[0]->appointmentCount);
    }

    public function test_loader_ignores_cancelled_and_excluded_appointments(): void
    {
        $op = $this->operator();
        $this->appointment($op, '2026-12-16 09:00:00', '2026-12-16 10:00:00');
        $this->appointment($op, '2026-12-16 10:00:00', '2026-12-16 11:00:00', 'cancelled');
        $excluded = $this->appointment($op, '2026-12-16 11:00:00', '2026-12-16 12:00:00');

        $ctx = $this->loader->load($this->at('2026-12-16'), [$op], $excluded);
        $this->assertSame(['2026-12-16 09:00/2026-12-16 10:00'], array_map([$this, 'fmt'], $ctx->operators[0]->busy));
    }

    public function test_loader_counts_confirmed_appointments(): void
    {
        $op = $this->operator();
        $this->appointment($op, '2026-12-16 09:00:00', '2026-12-16 10:00:00');
        $this->appointment($op, '2026-12-16 15:00:00', '2026-12-16 16:00:00');
        $this->appointment($op, '2026-12-16 12:00:00', '2026-12-16 13:00:00', 'cancelled');
        $this->appointment($op, '2026-12-17 09:00:00', '2026-12-17 10:00:00');

        $ctx = $this->loader->load($this->at('2026-12-16'), [$op]);
        $this->assertSame(2, $ctx->operators[0]->appointmentCount);
        $this->assertCount(2, $ctx->operators[0]->busy);
    }

    public function test_opening_hours_are_replaced_on_save(): void
    {
        $this->schedule->saveOpeningHours([new WeeklyRange(1, '09:00', '18:00'), new WeeklyRange(2, '09:00', '18:00')]);
        $this->schedule->saveOpeningHours([new WeeklyRange(5, '10:00', '20:00')]);
        $hours = $this->schedule->openingHours();
        $this->assertCount(1, $hours);
        $this->assertSame(5, $hours[0]->weekday);
    }

    public function test_delete_closure(): void
    {
        $id = $this->schedule->addClosure(new Closure(null, null, $this->at('2026-12-24 00:00'), $this->at('2026-12-25 00:00'), null));
        $this->schedule->deleteClosure($id);
        $this->assertSame([], $this->schedule->closuresBetween($this->at('2026-12-01'), $this->at('2027-01-01')));
    }

    /** Giornata in forma confrontabile: apertura, chiusure del salone, turni, impegni e conteggi per operatore. */
    private function dump(DayContext $c): array
    {
        return [
            'date' => $c->date->format('Y-m-d H:i'),
            'opening' => array_map([$this, 'fmt'], $c->opening),
            'closures' => array_map([$this, 'fmt'], $c->salonClosures),
            'operators' => array_map(fn ($o) => [
                'id' => $o->operatorId,
                'shifts' => array_map([$this, 'fmt'], $o->shifts),
                'busy' => array_map([$this, 'fmt'], $o->busy),
                'count' => $o->appointmentCount,
            ], $c->operators),
        ];
    }

    /**
     * Giornata calcolata come faceva il caricamento giorno per giorno prima di loadRange, con le query per singolo
     * operatore: il riferimento indipendente con cui confrontare loadRange (load() ora vi delega).
     * @param array<int> $operatorIds
     */
    private function referenceDay(DateTimeImmutable $date, array $operatorIds, ?int $exclude): DayContext
    {
        $appointments = new AppointmentRepository(self::$db);
        $dayStart = $date->setTimezone($this->tz)->setTime(0, 0);
        $dayEnd = $dayStart->modify('+1 day')->setTime(0, 0);
        $weekday = (int) $dayStart->format('N');
        $onDay = static fn (WeeklyRange $r): bool => $r->weekday === $weekday;
        $opening = array_map(static fn (WeeklyRange $r) => $r->toRange($dayStart), array_values(array_filter($this->schedule->openingHours(), $onDay)));
        $salon = [];
        $byOperator = [];
        foreach ($this->schedule->closuresBetween($dayStart, $dayEnd) as $c) {
            $clipped = new TimeRange(max($c->start, $dayStart), min($c->end, $dayEnd));
            if ($c->operatorId === null) {
                $salon[] = $clipped;
            } else {
                $byOperator[$c->operatorId][] = $clipped;
            }
        }
        $days = [];
        foreach ($this->operators->all() as $op) {
            if (!in_array($op->id, $operatorIds, true)) {
                continue;
            }
            $count = (int) self::$db->value(
                "SELECT COUNT(*) FROM appointments WHERE operator_id = ? AND status = 'confirmed' AND start_at >= ? AND start_at < ? AND id <> ?",
                [$op->id, $dayStart->format('Y-m-d H:i:s'), $dayEnd->format('Y-m-d H:i:s'), $exclude ?? 0]
            );
            $days[] = new \App\Availability\OperatorDay(
                $op->id,
                array_map(static fn (WeeklyRange $r) => $r->toRange($dayStart), array_values(array_filter($this->operators->shifts($op->id), $onDay))),
                array_merge($appointments->busyRanges($op->id, $dayStart, $dayEnd, $exclude), $byOperator[$op->id] ?? []),
                $count
            );
        }

        return new DayContext($dayStart, $opening, $salon, $days);
    }

    /** @return array{0:int,1:int,2:int,3:int} operatori A, B e C (disattivato) e un appuntamento di A da escludere */
    private function seedWeek(): array
    {
        $a = $this->operator('A', 1);
        $b = $this->operator('B', 2);
        $c = $this->operator('C', 3);
        $this->operators->setActive($c, false); // richiesto anche se disattivato (agenda: ha ancora appuntamenti)
        $everyDay = static fn (string $from, string $to): array => array_map(static fn (int $d) => new WeeklyRange($d, $from, $to), range(1, 7));
        $this->schedule->saveOpeningHours([new WeeklyRange(2, '09:00', '19:00'), new WeeklyRange(3, '09:00', '13:00'), new WeeklyRange(3, '14:00', '19:00'), new WeeklyRange(5, '10:00', '18:00'), new WeeklyRange(7, '00:00', '24:00')]);
        $this->operators->saveShifts($a, [new WeeklyRange(2, '09:00', '19:00'), new WeeklyRange(3, '09:00', '13:00'), new WeeklyRange(7, '00:00', '24:00')]);
        $this->operators->saveShifts($b, [new WeeklyRange(3, '14:00', '19:00'), new WeeklyRange(5, '10:00', '18:00')]);
        $this->operators->saveShifts($c, $everyDay('01:00', '04:00'));
        $this->appointment($a, '2026-12-15 09:00:00', '2026-12-15 10:00:00');
        $this->appointment($a, '2026-12-15 23:30:00', '2026-12-16 00:30:00'); // a cavallo della mezzanotte
        $excluded = $this->appointment($a, '2026-12-16 11:00:00', '2026-12-16 12:00:00');
        $this->appointment($a, '2026-12-16 09:00:00', '2026-12-16 10:00:00', 'cancelled');
        $this->appointment($b, '2026-12-18 10:00:00', '2026-12-18 11:00:00');
        $this->appointment($c, '2026-12-17 02:00:00', '2026-12-17 03:00:00');
        $this->schedule->addClosure(new Closure(null, null, $this->at('2026-12-17 12:00'), $this->at('2026-12-19 00:00'), 'Chiuso'));
        $this->schedule->addClosure(new Closure(null, $b, $this->at('2026-12-16 15:00'), $this->at('2026-12-16 16:00'), 'Medico'));
        // Settimane dei cambi d'ora: 28 marzo 2027 (manca l'ora 02:00) e 31 ottobre 2027 (02:00–03:00 due volte).
        foreach (['2027-03-28', '2027-10-31'] as $sunday) {
            $this->appointment($a, "$sunday 01:30:00", "$sunday 03:30:00");
            $this->appointment($c, "$sunday 01:00:00", "$sunday 02:00:00");
            $this->schedule->addClosure(new Closure(null, $a, $this->at("$sunday 22:00"), $this->at("$sunday 22:00")->modify('+1 day')->setTime(2, 0), 'Notte'));
        }

        return [$a, $b, $c, $excluded];
    }

    public function test_load_range_matches_an_independent_day_by_day_computation(): void
    {
        [$a, $b, $c, $excluded] = $this->seedWeek();
        foreach (['2026-12-14', '2027-03-24', '2027-10-27'] as $from) {
            foreach ([null, $excluded] as $exclude) {
                $range = $this->loader->loadRange($this->at($from), 7, [$c, $b, $a], $exclude);
                $this->assertCount(7, $range);
                for ($i = 0; $i < 7; $i++) {
                    $day = $this->at($from)->modify("+$i days");
                    $this->assertSame(
                        $this->dump($this->referenceDay($day, [$a, $b, $c], $exclude)),
                        $this->dump($range[$i]),
                        $day->format('Y-m-d') . ' escluso ' . var_export($exclude, true)
                    );
                }
            }
        }
        $wed = $this->dump($this->loader->loadRange($this->at('2026-12-14'), 7, [$a, $b])[2]);
        $this->assertSame(['2026-12-15 23:30/2026-12-16 00:30', '2026-12-16 11:00/2026-12-16 12:00'], $wed['operators'][0]['busy']);
        $this->assertSame(1, $wed['operators'][0]['count']);
        $this->assertSame(['2026-12-16 15:00/2026-12-16 16:00'], $wed['operators'][1]['busy']);
        $this->assertSame([$a, $b, $c], array_column($this->dump($this->loader->loadRange($this->at('2026-12-14'), 1, [$c, $a, $b])[0])['operators'], 'id'));
    }

    public function test_load_range_uses_a_constant_number_of_queries(): void
    {
        [$a, $b, $c] = $this->seedWeek();
        $pdo = new CountingPdo(self::dsn(self::databaseName()), self::env('TEST_DB_USER', 'booking'), self::env('TEST_DB_PASS', 'booking'));
        $db = new Database($pdo);
        $loader = new DayContextLoader(new OperatorRepository($db), new ScheduleRepository($db), new AppointmentRepository($db), 'Europe/Rome');

        $loader->loadRange($this->at('2026-12-14'), 2, [$a, $b, $c]);
        $two = $pdo->prepared;
        $pdo->prepared = 0;
        $loader->loadRange($this->at('2026-12-14'), 31, [$a, $b, $c]);
        $this->assertSame($two, $pdo->prepared);
    }

    public function test_count_for_day_can_exclude_the_appointment_being_edited(): void
    {
        $op = $this->operator();
        $this->appointment($op, '2026-12-16 09:00:00', '2026-12-16 10:00:00');
        $edited = $this->appointment($op, '2026-12-16 11:00:00', '2026-12-16 12:00:00');
        $repo = new AppointmentRepository(self::$db);

        $this->assertSame(2, $repo->countForDay($op, $this->at('2026-12-16 15:00')));
        $this->assertSame(1, $repo->countForDay($op, $this->at('2026-12-16 15:00'), $edited));
        $this->assertSame(1, $this->loader->load($this->at('2026-12-16'), [$op], $edited)->operators[0]->appointmentCount);
    }
}

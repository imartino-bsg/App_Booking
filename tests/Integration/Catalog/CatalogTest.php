<?php

declare(strict_types=1);

namespace Tests\Integration\Catalog;

use App\Booking\NotFound;
use App\Catalog\Operator;
use App\Catalog\OperatorRepository;
use App\Catalog\Service;
use App\Catalog\ServiceRepository;
use App\Catalog\WeeklyRange;
use DateTimeImmutable;
use DateTimeZone;
use Tests\Support\DbTestCase;

final class CatalogTest extends DbTestCase
{
    private ServiceRepository $services;
    private OperatorRepository $operators;

    protected function setUp(): void
    {
        parent::setUp();
        $this->services = new ServiceRepository(self::$db);
        $this->operators = new OperatorRepository(self::$db);
    }

    private function service(string $name, string $cat = 'Taglio', int $order = 0, bool $active = true): int
    {
        return $this->services->save(new Service(null, $cat, $name, 30, 2500, $active, $order));
    }

    private function operator(string $name, array $serviceIds, int $order = 0): int
    {
        return $this->operators->save(new Operator(null, $name, null, true, $order, $serviceIds));
    }

    public function test_find_capable_of_requires_all_services(): void
    {
        $taglio = $this->service('Taglio');
        $colore = $this->service('Colore', 'Colore');
        $giulia = $this->operator('Giulia', [$taglio, $colore], 1);
        $this->operator('Marco', [$taglio], 2);

        $both = $this->operators->findCapableOf([$taglio, $colore]);
        $this->assertSame([$giulia], array_map(fn (Operator $o) => $o->id, $both));
        $this->assertCount(2, $this->operators->findCapableOf([$taglio]));
    }

    public function test_find_capable_of_excludes_inactive_operators(): void
    {
        $taglio = $this->service('Taglio');
        $id = $this->operator('Giulia', [$taglio]);
        $this->operators->setActive($id, false);
        $this->assertSame([], $this->operators->findCapableOf([$taglio]));
        $this->assertCount(1, $this->operators->all());
        $this->assertFalse($this->operators->findById($id)->active);
    }

    public function test_inactive_service_hidden_from_active_but_found_by_id(): void
    {
        $a = $this->service('Piega', 'Piega', 2);
        $this->service('Barba', 'Altro', 1);
        $c = $this->service('Taglio', 'Altro', 0);
        $this->services->setActive($a, false);

        $active = array_map(fn (Service $s) => $s->name, $this->services->findActive());
        $this->assertSame(['Taglio', 'Barba'], $active);
        $this->assertCount(3, $this->services->all());

        $found = $this->services->findByIds([$a, $c]);
        $this->assertSame([$a, $c], array_keys($found));
        $this->assertFalse($found[$a]->active);
        $this->assertSame('Piega', $found[$a]->name);
        $this->assertSame([], $this->services->findByIds([]));
    }

    public function test_save_service_updates_existing_row(): void
    {
        $id = $this->service('Taglio');
        $this->services->save(new Service($id, 'Taglio', 'Taglio uomo', 45, null, true, 3));
        $s = $this->services->findByIds([$id])[$id];
        $this->assertSame('Taglio uomo', $s->name);
        $this->assertSame(45, $s->durationMinutes);
        $this->assertNull($s->priceFromCents);
    }

    public function test_save_operator_replaces_service_links(): void
    {
        $taglio = $this->service('Taglio');
        $colore = $this->service('Colore');
        $id = $this->operator('Giulia', [$taglio]);
        $this->operators->save(new Operator($id, 'Giulia R.', 'g.jpg', true, 5, [$colore]));

        $o = $this->operators->findById($id);
        $this->assertSame('Giulia R.', $o->name);
        $this->assertSame('g.jpg', $o->photo);
        $this->assertSame([$colore], $o->serviceIds);
        $this->assertNull($this->operators->findById(9999));
    }

    public function test_save_shifts_replaces_and_lists_in_order(): void
    {
        $id = $this->operator('Giulia', []);
        $this->operators->saveShifts($id, [new WeeklyRange(3, '09:00', '13:00'), new WeeklyRange(1, '09:00', '18:00')]);
        $this->operators->saveShifts($id, [new WeeklyRange(3, '14:00', '18:00'), new WeeklyRange(1, '09:00', '18:00')]);

        $shifts = $this->operators->shifts($id);
        $this->assertCount(2, $shifts);
        $this->assertSame([1, 3], [$shifts[0]->weekday, $shifts[1]->weekday]);
        $this->assertSame('14:00', $shifts[1]->start);
    }

    public function test_weekly_range_to_range_uses_wall_clock_and_24_00(): void
    {
        $date = new DateTimeImmutable('2026-12-16 00:00', new DateTimeZone('Europe/Rome'));
        $r = (new WeeklyRange(3, '09:30', '24:00'))->toRange($date);
        $this->assertSame('2026-12-16 09:30', $r->start->format('Y-m-d H:i'));
        $this->assertSame('2026-12-17 00:00', $r->end->format('Y-m-d H:i'));
    }

    public function test_saving_a_service_with_unknown_id_throws_not_found(): void
    {
        $this->expectException(NotFound::class);
        $this->services->save(new Service(999, 'Taglio', 'Fantasma', 30, null, true, 0));
    }

    public function test_saving_an_operator_with_unknown_id_throws_not_found(): void
    {
        $this->expectException(NotFound::class);
        $this->operators->save(new Operator(999, 'Fantasma', null, true, 0, []));
    }

    public function test_saving_unchanged_existing_rows_is_not_an_error(): void
    {
        $id = $this->service('Taglio');
        $s = $this->services->findByIds([$id])[$id];
        $this->assertSame($id, $this->services->save($s));
        $op = $this->operator('Giulia', [$id]);
        $this->assertSame($op, $this->operators->save($this->operators->findById($op)));
    }
}

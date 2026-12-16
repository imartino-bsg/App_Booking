<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Booking\NotFound;
use App\Db\Database;

/** I metodi che scrivono più tabelle non aprono transazioni: se serve, le apre il chiamante. */
final class OperatorRepository
{
    public function __construct(private Database $db)
    {
    }

    /** @return list<Operator> */
    public function findActive(): array
    {
        return $this->load('WHERE active = 1');
    }

    /** @return list<Operator> */
    public function all(): array
    {
        return $this->load('');
    }

    public function findById(int $id): ?Operator
    {
        return $this->load('WHERE id = ?', [$id])[0] ?? null;
    }

    /**
     * Operatori attivi che eseguono tutti i servizi indicati.
     * @param array<int> $serviceIds
     * @return list<Operator>
     */
    public function findCapableOf(array $serviceIds): array
    {
        $needed = array_values(array_unique(array_map('intval', $serviceIds)));
        return array_values(array_filter(
            $this->findActive(),
            static fn (Operator $o) => array_diff($needed, $o->serviceIds) === []
        ));
    }

    /** @throws NotFound se $o->id non esiste */
    public function save(Operator $o): int
    {
        $row = [
            'name' => $o->name,
            'photo' => $o->photo,
            'active' => $o->active ? 1 : 0,
            'sort_order' => $o->sortOrder,
        ];
        if ($o->id === null) {
            $id = $this->db->insert('operators', $row);
        } else {
            $id = $o->id;
            if ($this->db->value('SELECT 1 FROM operators WHERE id = ?', [$id]) === null) {
                throw new NotFound();
            }
            $this->db->update('operators', $row, ['id' => $id]);
        }
        $this->db->exec('DELETE FROM operator_services WHERE operator_id = ?', [$id]);
        foreach (array_unique(array_map('intval', $o->serviceIds)) as $serviceId) {
            $this->db->insert('operator_services', ['operator_id' => $id, 'service_id' => $serviceId]);
        }
        return $id;
    }

    public function setActive(int $id, bool $a): void
    {
        $this->db->update('operators', ['active' => $a ? 1 : 0], ['id' => $id]);
    }

    /** @return list<WeeklyRange> */
    public function shifts(int $operatorId): array
    {
        return array_map(
            static fn (array $r) => new WeeklyRange((int) $r['weekday'], (string) $r['start_time'], (string) $r['end_time']),
            $this->db->all(
                'SELECT weekday, start_time, end_time FROM operator_shifts WHERE operator_id = ? ORDER BY weekday, start_time',
                [$operatorId]
            )
        );
    }

    /**
     * Turni di più operatori con una sola query.
     * @param array<int> $operatorIds
     * @return array<int, list<WeeklyRange>>
     */
    public function shiftsFor(array $operatorIds): array
    {
        if ($operatorIds === []) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($operatorIds), '?'));
        $out = [];
        foreach ($this->db->all(
            "SELECT operator_id, weekday, start_time, end_time FROM operator_shifts WHERE operator_id IN ($in) ORDER BY weekday, start_time",
            array_values($operatorIds)
        ) as $r) {
            $out[(int) $r['operator_id']][] = new WeeklyRange((int) $r['weekday'], (string) $r['start_time'], (string) $r['end_time']);
        }

        return $out;
    }

    /** @param array<WeeklyRange> $ranges */
    public function saveShifts(int $operatorId, array $ranges): void
    {
        $this->db->exec('DELETE FROM operator_shifts WHERE operator_id = ?', [$operatorId]);
        foreach ($ranges as $r) {
            $this->db->insert('operator_shifts', [
                'operator_id' => $operatorId,
                'weekday' => $r->weekday,
                'start_time' => $r->start,
                'end_time' => $r->end,
            ]);
        }
    }

    /** @return list<Operator> */
    private function load(string $where, array $params = []): array
    {
        $rows = $this->db->all("SELECT * FROM operators $where ORDER BY sort_order, id", $params);
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static fn (array $r) => (int) $r['id'], $rows);
        $in = implode(', ', array_fill(0, count($ids), '?'));
        $links = [];
        foreach ($this->db->all("SELECT operator_id, service_id FROM operator_services WHERE operator_id IN ($in)", $ids) as $l) {
            $links[(int) $l['operator_id']][] = (int) $l['service_id'];
        }
        return array_map(static fn (array $r) => new Operator(
            (int) $r['id'],
            (string) $r['name'],
            $r['photo'] === null ? null : (string) $r['photo'],
            (bool) $r['active'],
            (int) $r['sort_order'],
            $links[(int) $r['id']] ?? [],
        ), $rows);
    }
}

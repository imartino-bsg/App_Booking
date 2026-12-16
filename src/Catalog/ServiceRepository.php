<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Booking\NotFound;
use App\Db\Database;

final class ServiceRepository
{
    public function __construct(private Database $db)
    {
    }

    /** @return list<Service> */
    public function findActive(): array
    {
        return $this->map($this->db->all(
            'SELECT * FROM services WHERE active = 1 ORDER BY category, sort_order, id'
        ));
    }

    /** @return list<Service> */
    public function all(): array
    {
        return $this->map($this->db->all('SELECT * FROM services ORDER BY category, sort_order, id'));
    }

    /**
     * Anche i servizi disattivati.
     * @param array<int> $ids
     * @return array<int, Service> indicizzati per id
     */
    public function findByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($ids), '?'));
        $out = [];
        foreach ($this->map($this->db->all("SELECT * FROM services WHERE id IN ($in)", $ids)) as $s) {
            $out[$s->id] = $s;
        }
        return $out;
    }

    /** @throws NotFound se $s->id non esiste */
    public function save(Service $s): int
    {
        $row = [
            'category' => $s->category,
            'name' => $s->name,
            'duration_min' => $s->durationMinutes,
            'price_from_cents' => $s->priceFromCents,
            'active' => $s->active ? 1 : 0,
            'sort_order' => $s->sortOrder,
        ];
        if ($s->id === null) {
            return $this->db->insert('services', $row);
        }
        if ($this->db->value('SELECT 1 FROM services WHERE id = ?', [$s->id]) === null) {
            throw new NotFound();
        }
        $this->db->update('services', $row, ['id' => $s->id]);
        return $s->id;
    }

    public function setActive(int $id, bool $active): void
    {
        $this->db->update('services', ['active' => $active ? 1 : 0], ['id' => $id]);
    }

    /** @return list<Service> */
    private function map(array $rows): array
    {
        return array_map(static fn (array $r) => new Service(
            (int) $r['id'],
            (string) $r['category'],
            (string) $r['name'],
            (int) $r['duration_min'],
            $r['price_from_cents'] === null ? null : (int) $r['price_from_cents'],
            (bool) $r['active'],
            (int) $r['sort_order'],
        ), $rows);
    }
}

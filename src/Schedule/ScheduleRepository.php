<?php

declare(strict_types=1);

namespace App\Schedule;

use App\Catalog\WeeklyRange;
use App\Db\Database;
use DateTimeImmutable;
use DateTimeZone;

/** saveOpeningHours esegue più istruzioni senza transazione: se serve, la apre il chiamante. */
final class ScheduleRepository
{
    private const FORMAT = 'Y-m-d H:i:s';

    public function __construct(private Database $db)
    {
    }

    /** @return list<WeeklyRange> */
    public function openingHours(): array
    {
        return array_map(
            static fn (array $r) => new WeeklyRange((int) $r['weekday'], (string) $r['start_time'], (string) $r['end_time']),
            $this->db->all('SELECT weekday, start_time, end_time FROM opening_hours ORDER BY weekday, start_time')
        );
    }

    /** @param array<WeeklyRange> $ranges */
    public function saveOpeningHours(array $ranges): void
    {
        $this->db->exec('DELETE FROM opening_hours');
        foreach ($ranges as $r) {
            $this->db->insert('opening_hours', [
                'weekday' => $r->weekday,
                'start_time' => $r->start,
                'end_time' => $r->end,
            ]);
        }
    }

    /**
     * Chiusure che si sovrappongono a [from, to), nel fuso di $from.
     * @return list<Closure>
     */
    public function closuresBetween(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $tz = $from->getTimezone();
        return array_map(static fn (array $r) => new Closure(
            (int) $r['id'],
            $r['operator_id'] === null ? null : (int) $r['operator_id'],
            new DateTimeImmutable($r['start_at'], $tz),
            new DateTimeImmutable($r['end_at'], $tz),
            $r['reason'] === null ? null : (string) $r['reason'],
        ), $this->db->all(
            'SELECT * FROM closures WHERE start_at < ? AND end_at > ? ORDER BY start_at, id',
            [$to->format(self::FORMAT), $from->format(self::FORMAT)]
        ));
    }

    /** Chiusura per id, con le date nel fuso indicato. */
    public function findClosure(int $id, DateTimeZone $tz): ?Closure
    {
        $r = $this->db->one('SELECT * FROM closures WHERE id = ?', [$id]);
        if ($r === null) {
            return null;
        }

        return new Closure(
            (int) $r['id'],
            $r['operator_id'] === null ? null : (int) $r['operator_id'],
            new DateTimeImmutable($r['start_at'], $tz),
            new DateTimeImmutable($r['end_at'], $tz),
            $r['reason'] === null ? null : (string) $r['reason'],
        );
    }

    public function addClosure(Closure $c): int
    {
        return $this->db->insert('closures', [
            'operator_id' => $c->operatorId,
            'start_at' => $c->start->format(self::FORMAT),
            'end_at' => $c->end->format(self::FORMAT),
            'reason' => $c->reason,
        ]);
    }

    public function deleteClosure(int $id): void
    {
        $this->db->exec('DELETE FROM closures WHERE id = ?', [$id]);
    }
}

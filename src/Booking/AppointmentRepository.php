<?php

declare(strict_types=1);

namespace App\Booking;

use App\Availability\TimeRange;
use App\Db\Database;
use DateTimeImmutable;

final class AppointmentRepository
{
    private const FORMAT = 'Y-m-d H:i:s';

    public function __construct(private Database $db)
    {
    }

    /**
     * Appuntamenti confermati dell'operatore che si sovrappongono a [from, to), nel fuso di $from.
     * @return list<TimeRange>
     */
    public function busyRanges(int $operatorId, DateTimeImmutable $from, DateTimeImmutable $to, ?int $excludeId = null): array
    {
        $sql = "SELECT start_at, end_at FROM appointments
                WHERE operator_id = ? AND status = 'confirmed' AND start_at < ? AND end_at > ?";
        $params = [$operatorId, $to->format(self::FORMAT), $from->format(self::FORMAT)];
        if ($excludeId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeId;
        }
        $tz = $from->getTimezone();
        return array_map(
            static fn (array $r) => new TimeRange(new DateTimeImmutable($r['start_at'], $tz), new DateTimeImmutable($r['end_at'], $tz)),
            $this->db->all($sql . ' ORDER BY start_at', $params)
        );
    }

    /** Appuntamenti confermati che iniziano nella giornata di $date. */
    public function countForDay(int $operatorId, DateTimeImmutable $date): int
    {
        $start = $date->setTime(0, 0);
        $end = $start->modify('+1 day')->setTime(0, 0);
        return (int) $this->db->value(
            "SELECT COUNT(*) FROM appointments
             WHERE operator_id = ? AND status = 'confirmed' AND start_at >= ? AND start_at < ?",
            [$operatorId, $start->format(self::FORMAT), $end->format(self::FORMAT)]
        );
    }
}

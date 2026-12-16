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

    /** Appuntamenti confermati che iniziano nella giornata di $date, senza $excludeId (l'appuntamento in modifica). */
    public function countForDay(int $operatorId, DateTimeImmutable $date, ?int $excludeId = null): int
    {
        $start = $date->setTime(0, 0);

        return $this->countsByDay([$operatorId], $start, $start->modify('+1 day')->setTime(0, 0), $excludeId)[$operatorId][$start->format('Y-m-d')] ?? 0;
    }

    /**
     * Confermati degli operatori che si sovrappongono a [from, to), nel fuso di $from, con una sola query.
     * @param array<int> $operatorIds
     * @return array<int, list<TimeRange>> per operatore, in ordine di inizio
     */
    public function busyByOperator(array $operatorIds, DateTimeImmutable $from, DateTimeImmutable $to, ?int $excludeId = null): array
    {
        if ($operatorIds === []) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($operatorIds), '?'));
        $sql = "SELECT operator_id, start_at, end_at FROM appointments
                WHERE operator_id IN ($in) AND status = 'confirmed' AND start_at < ? AND end_at > ?";
        $params = [...array_values($operatorIds), $to->format(self::FORMAT), $from->format(self::FORMAT)];
        if ($excludeId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeId;
        }
        $tz = $from->getTimezone();
        $out = [];
        foreach ($this->db->all($sql . ' ORDER BY start_at, id', $params) as $r) {
            $out[(int) $r['operator_id']][] = new TimeRange(new DateTimeImmutable($r['start_at'], $tz), new DateTimeImmutable($r['end_at'], $tz));
        }

        return $out;
    }

    /**
     * Confermati che iniziano in [from, to), contati per operatore e giorno ('Y-m-d'), con una sola query.
     * @param array<int> $operatorIds
     * @return array<int, array<string, int>>
     */
    public function countsByDay(array $operatorIds, DateTimeImmutable $from, DateTimeImmutable $to, ?int $excludeId = null): array
    {
        if ($operatorIds === []) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($operatorIds), '?'));
        $sql = "SELECT operator_id, DATE(start_at) AS day, COUNT(*) AS n FROM appointments
                WHERE operator_id IN ($in) AND status = 'confirmed' AND start_at >= ? AND start_at < ?";
        $params = [...array_values($operatorIds), $from->format(self::FORMAT), $to->format(self::FORMAT)];
        if ($excludeId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeId;
        }
        $out = [];
        foreach ($this->db->all($sql . ' GROUP BY operator_id, DATE(start_at)', $params) as $r) {
            $out[(int) $r['operator_id']][(string) $r['day']] = (int) $r['n'];
        }

        return $out;
    }

    public function findById(int $id): ?Appointment
    {
        return $this->load('WHERE id = ?', [$id])[0] ?? null;
    }

    /**
     * Appuntamenti confermati che iniziano nella giornata di $date.
     * @return list<Appointment>
     */
    public function forDay(DateTimeImmutable $date): array
    {
        $start = $date->setTime(0, 0);
        $end = $start->modify('+1 day')->setTime(0, 0);
        return $this->load(
            "WHERE status = 'confirmed' AND start_at >= ? AND start_at < ?",
            [$start->format(self::FORMAT), $end->format(self::FORMAT)]
        );
    }

    /**
     * Confermati del cliente che iniziano da $now in poi.
     * @return list<Appointment>
     */
    public function upcomingForCustomer(int $customerId, DateTimeImmutable $now): array
    {
        return $this->load(
            "WHERE customer_id = ? AND status = 'confirmed' AND start_at >= ?",
            [$customerId, $now->format(self::FORMAT)]
        );
    }

    /**
     * Confermati che iniziano in [$from, $to); chi li invia decide a chi mandare il promemoria.
     * @return list<Appointment>
     */
    public function dueForReminder(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return $this->load(
            "WHERE status = 'confirmed' AND start_at >= ? AND start_at < ?",
            [$from->format(self::FORMAT), $to->format(self::FORMAT)]
        );
    }

    /**
     * Non apre transazioni: se serve, le apre il chiamante.
     * @param array<string, mixed> $row colonne di appointments
     * @param array<array{service_id: ?int, name: string, duration_min: int, price_from_cents: ?int}> $services
     */
    public function insert(array $row, array $services): int
    {
        $id = $this->db->insert('appointments', $row);
        $this->insertServices($id, $services);
        return $id;
    }

    /**
     * Non apre transazioni. Con $services null i servizi restano quelli esistenti.
     * @param array<string, mixed> $row
     * @param array<array{service_id: ?int, name: string, duration_min: int, price_from_cents: ?int}>|null $services
     */
    public function update(int $id, array $row, ?array $services): void
    {
        if ($row !== []) {
            $this->db->update('appointments', $row, ['id' => $id]);
        }
        if ($services !== null) {
            $this->db->exec('DELETE FROM appointment_services WHERE appointment_id = ?', [$id]);
            $this->insertServices($id, $services);
        }
    }

    public function cancel(int $id, DateTimeImmutable $at): void
    {
        $this->db->exec(
            "UPDATE appointments SET status = 'cancelled', cancelled_at = ? WHERE id = ? AND status = 'confirmed'",
            [$at->format(self::FORMAT), $id]
        );
    }

    /**
     * Confermati dell'operatore che si sovrappongono a $r.
     * @return list<Appointment>
     */
    public function overlapping(int $operatorId, TimeRange $r, ?int $excludeId): array
    {
        $where = "WHERE operator_id = ? AND status = 'confirmed' AND start_at < ? AND end_at > ?";
        $params = [$operatorId, $r->end->format(self::FORMAT), $r->start->format(self::FORMAT)];
        if ($excludeId !== null) {
            $where .= ' AND id <> ?';
            $params[] = $excludeId;
        }
        return $this->load($where, $params);
    }

    /** @param array<array{service_id: ?int, name: string, duration_min: int, price_from_cents: ?int}> $services */
    private function insertServices(int $appointmentId, array $services): void
    {
        foreach ($services as $s) {
            $this->db->insert('appointment_services', [
                'appointment_id' => $appointmentId,
                'service_id' => $s['service_id'],
                'name' => $s['name'],
                'duration_min' => $s['duration_min'],
                'price_from_cents' => $s['price_from_cents'],
            ]);
        }
    }

    /** @return list<Appointment> */
    private function load(string $where, array $params): array
    {
        $rows = $this->db->all("SELECT * FROM appointments $where ORDER BY start_at, id", $params);
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static fn (array $r) => (int) $r['id'], $rows);
        $in = implode(', ', array_fill(0, count($ids), '?'));
        $byAppointment = [];
        foreach ($this->db->all("SELECT * FROM appointment_services WHERE appointment_id IN ($in) ORDER BY id", $ids) as $s) {
            $byAppointment[(int) $s['appointment_id']][] = new AppointmentService(
                $s['service_id'] === null ? null : (int) $s['service_id'],
                (string) $s['name'],
                (int) $s['duration_min'],
                $s['price_from_cents'] === null ? null : (int) $s['price_from_cents'],
            );
        }
        return array_map(static fn (array $r) => new Appointment(
            (int) $r['id'],
            (int) $r['operator_id'],
            $r['customer_id'] === null ? null : (int) $r['customer_id'],
            (string) $r['customer_name'],
            $r['customer_phone'] === null ? null : (string) $r['customer_phone'],
            $r['customer_email'] === null ? null : (string) $r['customer_email'],
            new DateTimeImmutable($r['start_at']),
            new DateTimeImmutable($r['end_at']),
            (string) $r['source'],
            (string) $r['status'],
            (bool) $r['send_emails'],
            $r['notes'] === null ? null : (string) $r['notes'],
            $byAppointment[(int) $r['id']] ?? [],
            new DateTimeImmutable($r['created_at']),
            $r['rescheduled_at'] === null ? null : new DateTimeImmutable($r['rescheduled_at']),
        ), $rows);
    }
}

<?php

declare(strict_types=1);

namespace App\Web;

use App\Booking\Appointment;
use App\Booking\AppointmentService;
use App\Booking\ManualAppointment;
use App\Catalog\Operator;
use App\Catalog\OperatorRepository;
use App\Catalog\ServiceRepository;
use App\Customers\PhoneNumber;
use App\Schedule\Closure;
use App\Support\DateInput;
use DateTimeZone;

/**
 * Valida i corpi JSON dell'agenda del titolare (appuntamenti manuali e blocchi).
 * Restituisce l'oggetto di dominio oppure gli errori per campo, con i testi mostrati nella scheda.
 */
final class AgendaInput
{
    private const MAX_DURATION = 600;
    private const MAX_NAME = 120;
    private const MAX_EMAIL = 190;
    private const MAX_NOTES = 2000;
    private const MAX_REASON = 160;

    public function __construct(
        private readonly OperatorRepository $operators,
        private readonly ServiceRepository $services,
        private readonly DateTimeZone $tz,
    ) {
    }

    /**
     * Servizi e operatori disattivati non si usano per un nuovo appuntamento; in modifica restano validi quelli già
     * presenti in $existing.
     * @param array<string,mixed> $in
     * @return array{appointment: ?ManualAppointment, force: bool, errors: array<string,string>}
     */
    public function appointment(array $in, ?Appointment $existing = null): array
    {
        $errors = [];

        $operator = $this->operator($in['operatorId'] ?? null);
        $operatorId = $operator?->id;
        if ($operator === null) {
            $errors['operatorId'] = 'Scegli un operatore.';
        } elseif (!$operator->active && $operator->id !== $existing?->operatorId) {
            $errors['operatorId'] = 'Operatore non più attivo.';
        }

        $serviceIds = $this->serviceIds($in['serviceIds'] ?? null);
        $found = $serviceIds === [] ? [] : $this->services->findByIds($serviceIds);
        $kept = $existing === null ? [] : array_map(static fn (AppointmentService $s) => $s->serviceId, $existing->services);
        if ($serviceIds === []) {
            $errors['serviceIds'] = 'Scegli almeno un servizio.';
        } elseif (count($found) !== count($serviceIds)) {
            $errors['serviceIds'] = 'Servizio non valido.';
        } else {
            foreach ($found as $s) {
                if (!$s->active && !in_array($s->id, $kept, true)) {
                    $errors['serviceIds'] = 'Servizio non più disponibile.';
                }
            }
        }

        $day = DateInput::day($in['date'] ?? null, $this->tz);
        if ($day === null) {
            $errors['date'] = 'Data non valida.';
        }
        $time = self::time($in['time'] ?? null);
        if ($time === null) {
            $errors['time'] = 'Ora non valida.';
        }

        $duration = null;
        $rawDuration = $in['durationMinutes'] ?? null;
        if ($rawDuration !== null && $rawDuration !== '') {
            $duration = self::positiveInt($rawDuration);
            if ($duration === null || $duration % 5 !== 0 || $duration > self::MAX_DURATION) {
                $errors['durationMinutes'] = 'Durata non valida.';
            }
        }

        $name = self::text($in['customerName'] ?? null);
        if ($name === '') {
            $errors['customerName'] = 'Inserisci il nome del cliente.';
        } elseif (mb_strlen($name) > self::MAX_NAME) {
            $errors['customerName'] = 'Nome troppo lungo.';
        }

        $phone = self::text($in['phone'] ?? null);
        if ($phone !== '' && PhoneNumber::normalize($phone) === null) {
            $errors['phone'] = 'Numero di telefono non valido.';
        }

        $email = self::text($in['email'] ?? null);
        if ($email !== '' && (strlen($email) > self::MAX_EMAIL || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            $errors['email'] = 'Indirizzo email non valido.';
        }

        $notes = self::text($in['notes'] ?? null);
        if (mb_strlen($notes) > self::MAX_NOTES) {
            $errors['notes'] = 'Note troppo lunghe.';
        }

        if ($errors !== []) {
            return ['appointment' => null, 'force' => false, 'errors' => $errors];
        }

        return [
            'appointment' => new ManualAppointment(
                (int) $operatorId,
                $serviceIds,
                $day->setTime($time[0], $time[1]),
                $duration,
                $name,
                $phone === '' ? null : $phone,
                $email === '' ? null : $email,
                ($in['sendEmails'] ?? false) === true,
                $notes === '' ? null : $notes,
                array_key_exists('phone', $in),
                array_key_exists('email', $in),
            ),
            'force' => ($in['force'] ?? false) === true,
            'errors' => [],
        ];
    }

    /**
     * Blocco di una fascia: operatorId null = chiusura di tutto il salone.
     * @param array<string,mixed> $in
     * @return array{block: ?Closure, errors: array<string,string>}
     */
    public function block(array $in): array
    {
        $errors = [];

        $rawOperator = $in['operatorId'] ?? null;
        $operatorId = null;
        if ($rawOperator !== null && $rawOperator !== '') {
            $operatorId = $this->operator($rawOperator)?->id;
            if ($operatorId === null) {
                $errors['operatorId'] = 'Scegli un operatore.';
            }
        }

        $day = DateInput::day($in['date'] ?? null, $this->tz);
        if ($day === null) {
            $errors['date'] = 'Data non valida.';
        }
        $start = self::time($in['start'] ?? null);
        if ($start === null) {
            $errors['start'] = 'Ora non valida.';
        }
        // "24:00" = fino a mezzanotte (fine della giornata), ammesso solo come fine.
        $end = ($in['end'] ?? null) === '24:00' ? [24, 0] : self::time($in['end'] ?? null);
        if ($end === null) {
            $errors['end'] = 'Ora non valida.';
        } elseif ($start !== null && $end <= $start) {
            $errors['end'] = 'La fine deve essere dopo l\'inizio.';
        }

        $reason = self::text($in['reason'] ?? null);
        if (mb_strlen($reason) > self::MAX_REASON) {
            $errors['reason'] = 'Motivo troppo lungo.';
        }

        if ($errors !== []) {
            return ['block' => null, 'errors' => $errors];
        }

        return [
            'block' => new Closure(
                null,
                $operatorId,
                $day->setTime($start[0], $start[1]),
                $end[0] === 24 ? $day->modify('+1 day')->setTime(0, 0) : $day->setTime($end[0], $end[1]),
                $reason === '' ? null : $reason,
            ),
            'errors' => [],
        ];
    }

    private function operator(mixed $raw): ?Operator
    {
        $id = self::positiveInt($raw);

        return $id === null ? null : $this->operators->findById($id);
    }

    /** @return list<int> vuota se l'input non è una lista di id validi */
    private function serviceIds(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $ids = [];
        foreach ($raw as $v) {
            $id = self::positiveInt($v);
            if ($id === null) {
                return [];
            }
            $ids[] = $id;
        }

        return array_values(array_unique($ids));
    }

    /** "HH:MM" tra 00:00 e 23:59 → [ore, minuti], altrimenti null. */
    private static function time(mixed $raw): ?array
    {
        if (!is_string($raw) || preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $raw, $m) !== 1) {
            return null;
        }

        return [(int) $m[1], (int) $m[2]];
    }

    private static function positiveInt(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return $raw > 0 ? $raw : null;
        }
        if (is_string($raw) && preg_match('/^[1-9]\d{0,8}$/', $raw) === 1) {
            return (int) $raw;
        }

        return null;
    }

    private static function text(mixed $raw): string
    {
        return is_string($raw) ? trim($raw) : '';
    }
}

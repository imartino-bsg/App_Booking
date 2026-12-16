<?php

declare(strict_types=1);

namespace App\Booking;

use App\Availability\AvailabilityCalculator;
use App\Availability\Rules;
use App\Availability\Slot;
use App\Availability\TimeRange;
use App\Catalog\OperatorRepository;
use App\Clock;
use App\Catalog\Service;
use App\Catalog\ServiceRepository;
use App\Config\Settings;
use App\Customers\Customer;
use App\Customers\CustomerRepository;
use App\Customers\PhoneNumber;
use App\Db\Database;
use App\Notify\Kind;
use App\Notify\Notifier;
use App\Schedule\Closure;
use App\Schedule\DayContextLoader;
use App\Schedule\ScheduleRepository;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Nucleo delle prenotazioni. Ogni scrittura apre l'unica transazione (Database::transaction non è annidabile)
 * e prende prima il blocco sulle righe degli operatori coinvolti (per una modifica: il vecchio e il nuovo, in
 * ordine di id); le notifiche partono solo dopo il commit.
 */
final class BookingService
{
    private const FORMAT = 'Y-m-d H:i:s';

    /** @var ?\Closure(int):void seam di test: chiamata prima di ogni tentativo di blocco (vedi onBeforeLock) */
    private ?\Closure $beforeLock = null;

    public function __construct(
        private Database $db,
        private ServiceRepository $services,
        private OperatorRepository $operators,
        private DayContextLoader $loader,
        private AppointmentRepository $appointments,
        private CustomerRepository $customers,
        private AvailabilityCalculator $calculator,
        private Settings $settings,
        private Notifier $notifier,
        private Clock $clock,
        private ScheduleRepository $schedule,
    ) {
    }

    /**
     * Solo per i test: $hook riceve il numero del tentativo, dopo la lettura dell'operatore e prima del blocco,
     * per simulare un'altra richiesta che sposta l'appuntamento in quel momento.
     * @param ?\Closure(int):void $hook
     */
    public function onBeforeLock(?\Closure $hook): void
    {
        $this->beforeLock = $hook;
    }

    /** @throws SlotUnavailable */
    public function bookOnline(BookingRequest $r, Customer $c, DateTimeImmutable $now): Appointment
    {
        $serviceIds = $this->cleanServiceIds($r->serviceIds);
        $found = $this->services->findByIds($serviceIds);
        $this->assertAllFound($serviceIds, $found);
        foreach ($found as $s) {
            if (!$s->active) {
                throw new SlotUnavailable();
            }
        }

        $candidates = array_map(
            static fn ($o) => $o->id,
            array_filter(
                $this->operators->findCapableOf($serviceIds),
                static fn ($o) => $r->operatorId === null || $o->id === $r->operatorId
            )
        );
        if ($candidates === []) {
            throw new SlotUnavailable();
        }

        $duration = array_sum(array_map(static fn (Service $s) => $s->durationMinutes, $found));
        $rules = Rules::fromSettings($this->settings);

        $appointment = $this->db->transaction(function () use ($r, $c, $now, $serviceIds, $found, $candidates, $duration, $rules): Appointment {
            $this->lockOperators($candidates);
            $day = $this->loader->load($r->start, $candidates);
            $slot = $this->findSlot($this->calculator->slotsFor($day, $duration, $rules, $now), $r->start);
            if ($slot === null || ($r->operatorId !== null && !in_array($r->operatorId, $slot->operatorIds, true))) {
                throw new SlotUnavailable();
            }
            $operatorId = $r->operatorId ?? $this->calculator->pickOperator($slot, $day);

            $id = $this->appointments->insert([
                'operator_id' => $operatorId,
                'customer_id' => $c->id,
                'customer_name' => $c->name,
                'customer_phone' => $c->phone,
                'customer_email' => $c->email,
                'start_at' => $slot->start->format(self::FORMAT),
                'end_at' => $slot->end->format(self::FORMAT),
                'source' => 'web',
                'status' => 'confirmed',
                'send_emails' => 1,
                'notes' => null,
                'created_at' => $now->format(self::FORMAT),
            ], $this->serviceRows($serviceIds, $found));

            return $this->appointments->findById($id);
        });

        $this->notifier->notify(Kind::BookingConfirmed, $appointment);
        $this->notifier->notify(Kind::SalonNewBooking, $appointment);

        return $appointment;
    }

    /** @throws OverlapConflict */
    public function createManual(ManualAppointment $m, bool $force): Appointment
    {
        $prepared = $this->prepareManual($m);

        return $this->db->transaction(function () use ($m, $force, $prepared): Appointment {
            $this->lockOperators([$m->operatorId]);
            $range = $this->assertNoConflict($m, null, $force, $prepared['minutes']);
            $customer = $this->customers->findOrCreateManual($m->customerName, $prepared['phone'], $this->emailOrNull($m));

            $id = $this->appointments->insert(
                $this->manualRow($m, $range, $customer?->id, $m->customerName, $prepared['phone'], $this->emailOrNull($m)) + [
                    'source' => 'manual',
                    'status' => 'confirmed',
                    'created_at' => $this->clock->now()->format(self::FORMAT),
                ],
                $prepared['rows']
            );

            return $this->appointments->findById($id);
        });
    }

    /** @throws NotFound|OverlapConflict */
    public function updateBySalon(int $id, ManualAppointment $m, bool $force): Appointment
    {
        $appointment = $this->withAppointmentLocked($id, [$m->operatorId], function (Appointment $existing) use ($id, $m, $force): Appointment {
            $prepared = $this->prepareManual($m, $existing);
            // Stessi servizi e nessuna durata forzata: lo storico (nomi, prezzi, durata) resta intatto.
            $currentIds = array_map(static fn (AppointmentService $s) => $s->serviceId, $existing->services);
            $requestedIds = $this->cleanServiceIds($m->serviceIds);
            sort($currentIds);
            sort($requestedIds);
            $keepSnapshot = $m->durationOverride === null && $currentIds === $requestedIds;
            $minutes = $keepSnapshot
                ? intdiv($existing->end->getTimestamp() - $existing->start->getTimestamp(), 60)
                : $prepared['minutes'];

            $range = $this->assertNoConflict($m, $id, $force, $minutes);

            $name = trim($m->customerName) !== '' ? $m->customerName : $existing->customerName;
            if ($existing->source === 'web') {
                // U1: i contatti di una prenotazione online sono del cliente Google, l'agenda non li cambia.
                $phone = $existing->customerPhone;
                $email = $existing->customerEmail;
                $customerId = $existing->customerId;
            } else {
                // U1: su un appuntamento manuale vale ciò che c'è nella scheda, anche vuoto (campo assente = invariato);
                // la scheda cliente segue.
                $phone = $m->phoneGiven ? $prepared['phone'] : $existing->customerPhone;
                $email = $m->emailGiven ? $this->emailOrNull($m) : $existing->customerEmail;
                $customerId = $existing->customerId;
                if ($customerId !== null) {
                    $this->customers->updateContacts($customerId, array_merge(
                        $m->phoneGiven ? ['phone' => $phone] : [],
                        $m->emailGiven ? ['email' => $email] : [],
                    ));
                } else {
                    $customerId = $this->customers->findOrCreateManual($name, $phone, $email)?->id;
                }
            }

            $row = $this->manualRow($m, $range, $customerId, $name, $phone, $email);
            if ($range->start->format(self::FORMAT) !== $existing->start->format(self::FORMAT)) {
                // U3: da qui si riconta la finestra del promemoria per il nuovo orario.
                $row['rescheduled_at'] = $this->clock->now()->format(self::FORMAT);
            }
            $this->appointments->update($id, $row, $keepSnapshot ? null : $prepared['rows']);

            return $this->appointments->findById($id);
        });

        $this->notifier->notify(Kind::ChangedBySalon, $appointment);

        return $appointment;
    }

    /** @throws NotFound */
    public function cancelBySalon(int $id, DateTimeImmutable $now): void
    {
        $appointment = $this->cancelLocked($id, $now, null);
        $this->notifier->notify(Kind::CancelledBySalon, $appointment);
    }

    /** @throws NotFound|CancellationTooLate */
    public function cancelByCustomer(int $id, int $customerId, DateTimeImmutable $now): void
    {
        $appointment = $this->cancelLocked($id, $now, $customerId);
        $this->notifier->notify(Kind::CancelledByCustomer, $appointment);
        $this->notifier->notify(Kind::SalonCancellation, $appointment);
    }

    /** Annulla in transazione, con il blocco sull'operatore; $customerId non null = disdetta del cliente. */
    private function cancelLocked(int $id, DateTimeImmutable $now, ?int $customerId): Appointment
    {
        return $this->withAppointmentLocked($id, [], function (Appointment $current) use ($id, $now, $customerId): Appointment {
            if ($customerId !== null) {
                if ($current->customerId !== $customerId) {
                    throw new NotFound();
                }
                $hours = $this->settings->int('cancel_deadline_hours');
                if ($current->start < $now->modify('+' . $hours . ' hours')) {
                    throw new CancellationTooLate();
                }
            }
            $this->appointments->cancel($id, $now);

            return $this->appointments->findById($id);
        });
    }

    /**
     * Esegue $fn in transazione con il blocco sull'operatore attuale dell'appuntamento e su $operatorIds (in ordine
     * di id, prima di ogni altra lettura). Se nel frattempo un'altra richiesta l'ha spostato su un operatore non
     * bloccato, si ricomincia con quello.
     * @template T
     * @param array<int> $operatorIds
     * @param callable(Appointment):T $fn riceve l'appuntamento confermato, riletto sotto il blocco
     * @return T
     * @throws NotFound
     */
    private function withAppointmentLocked(int $id, array $operatorIds, callable $fn): mixed
    {
        $operatorId = $this->appointments->findById($id)?->operatorId ?? throw new NotFound();
        for ($attempt = 1; ; $attempt++) {
            if ($this->beforeLock !== null) {
                ($this->beforeLock)($attempt);
            }
            $locked = array_merge($operatorIds, [$operatorId]);
            $moved = null;
            $result = $this->db->transaction(function () use ($id, $locked, $fn, &$moved): mixed {
                $this->lockOperators($locked);
                $current = $this->requireConfirmed($id);
                if (!in_array($current->operatorId, $locked, true)) {
                    $moved = $current->operatorId;

                    return null;
                }

                return $fn($current);
            });
            if ($moved === null) {
                return $result;
            }
            if ($attempt >= 3) {
                throw new \RuntimeException("Appuntamento $id spostato di continuo: operazione non riuscita.");
            }
            $operatorId = $moved;
        }
    }

    private function requireConfirmed(int $id): Appointment
    {
        $a = $this->appointments->findById($id);
        if ($a === null || $a->status !== 'confirmed') {
            throw new NotFound();
        }

        return $a;
    }

    /**
     * Valida e prepara servizi, durata e telefono di un appuntamento manuale. Servizi e operatori disattivati sono
     * rifiutati, tranne quelli già presenti nell'appuntamento in modifica ($existing).
     * @return array{rows: array, minutes: int, phone: ?string}
     */
    private function prepareManual(ManualAppointment $m, ?Appointment $existing = null): array
    {
        $serviceIds = $this->cleanServiceIds($m->serviceIds);
        $found = $this->services->findByIds($serviceIds);
        $this->assertAllFound($serviceIds, $found);
        $kept = $existing === null ? [] : array_map(static fn (AppointmentService $s) => $s->serviceId, $existing->services);
        foreach ($found as $s) {
            if (!$s->active && !in_array($s->id, $kept, true)) {
                throw new InvalidArgumentException("Servizio disattivato: {$s->id}");
            }
        }
        $operator = $this->operators->findById($m->operatorId);
        if ($operator === null) {
            throw new InvalidArgumentException('Operatore inesistente.');
        }
        if (!$operator->active && $operator->id !== $existing?->operatorId) {
            throw new InvalidArgumentException("Operatore disattivato: {$operator->id}");
        }
        $minutes = $m->durationOverride ?? array_sum(array_map(static fn (Service $s) => $s->durationMinutes, $found));
        if ($minutes <= 0) {
            throw new InvalidArgumentException('La durata deve essere positiva.');
        }

        return [
            'rows' => $this->serviceRows($serviceIds, $found),
            'minutes' => $minutes,
            'phone' => $m->phone === null ? null : PhoneNumber::normalize($m->phone),
        ];
    }

    /** @throws OverlapConflict */
    private function assertNoConflict(ManualAppointment $m, ?int $excludeId, bool $force, int $minutes): TimeRange
    {
        $range = new TimeRange($m->start, $m->start->modify('+' . $minutes . ' minutes'));
        if (!$force) {
            $conflicts = $this->appointments->overlapping($m->operatorId, $range, $excludeId);
            // U2: anche i blocchi dell'operatore e le chiusure del salone sono conflitti.
            $blocks = array_values(array_filter(
                $this->schedule->closuresBetween($range->start, $range->end),
                static fn (Closure $c): bool => $c->operatorId === null || $c->operatorId === $m->operatorId
            ));
            if ($conflicts !== [] || $blocks !== []) {
                throw new OverlapConflict($conflicts, $blocks, $range);
            }
        }

        return $range;
    }

    /** @return array<string, mixed> */
    private function manualRow(ManualAppointment $m, TimeRange $range, ?int $customerId, string $name, ?string $phone, ?string $email): array
    {
        return [
            'operator_id' => $m->operatorId,
            'customer_id' => $customerId,
            'customer_name' => $name,
            'customer_phone' => $phone,
            'customer_email' => $email,
            'start_at' => $range->start->format(self::FORMAT),
            'end_at' => $range->end->format(self::FORMAT),
            'send_emails' => $m->sendEmails ? 1 : 0,
            'notes' => $m->notes,
        ];
    }

    private function emailOrNull(ManualAppointment $m): ?string
    {
        $email = $m->email === null ? '' : trim($m->email);

        return $email === '' ? null : $email;
    }

    /**
     * @param array<int> $ids
     * @return list<int>
     */
    private function cleanServiceIds(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            throw new InvalidArgumentException('Serve almeno un servizio.');
        }

        return $ids;
    }

    /**
     * @param array<int> $ids
     * @param array<int, Service> $found
     */
    private function assertAllFound(array $ids, array $found): void
    {
        foreach ($ids as $id) {
            if (!isset($found[$id])) {
                throw new InvalidArgumentException("Servizio inesistente: $id");
            }
        }
    }

    /**
     * Righe di appointment_services nell'ordine richiesto.
     * @param array<int> $ids
     * @param array<int, Service> $found
     */
    private function serviceRows(array $ids, array $found): array
    {
        return array_map(static fn (int $id) => [
            'service_id' => $id,
            'name' => $found[$id]->name,
            'duration_min' => $found[$id]->durationMinutes,
            'price_from_cents' => $found[$id]->priceFromCents,
        ], $ids);
    }

    /** @param array<Slot> $slots */
    private function findSlot(array $slots, DateTimeImmutable $start): ?Slot
    {
        foreach ($slots as $slot) {
            if ($slot->start->getTimestamp() === $start->getTimestamp()) {
                return $slot;
            }
        }

        return null;
    }

    /**
     * Deve essere la prima lettura della transazione: le letture successive vedono tutto ciò che
     * chi teneva il blocco ha già confermato.
     * @param array<int> $operatorIds
     */
    private function lockOperators(array $operatorIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $operatorIds)));
        sort($ids);
        $in = implode(', ', array_fill(0, count($ids), '?'));
        $this->db->all("SELECT id FROM operators WHERE id IN ($in) ORDER BY id FOR UPDATE", $ids);
    }
}

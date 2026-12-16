<?php

declare(strict_types=1);

namespace Tests\Integration\Booking;

use App\Availability\AvailabilityCalculator;
use App\Booking\AppointmentRepository;
use App\Booking\BookingRequest;
use App\Booking\BookingService;
use App\Booking\CancellationTooLate;
use App\Booking\ManualAppointment;
use App\Booking\NotFound;
use App\Booking\OverlapConflict;
use App\Booking\SlotUnavailable;
use App\Catalog\Operator;
use App\Catalog\OperatorRepository;
use App\Catalog\Service;
use App\Catalog\ServiceRepository;
use App\Catalog\WeeklyRange;
use App\Config\Settings;
use App\Customers\Customer;
use App\Customers\CustomerRepository;
use App\Notify\Kind;
use App\Schedule\Closure;
use App\Schedule\DayContextLoader;
use App\Schedule\ScheduleRepository;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Tests\Support\DbTestCase;
use Tests\Support\FixedClock;
use Tests\Support\SpyNotifier;

final class BookingServiceTest extends DbTestCase
{
    private BookingService $svc;
    private SpyNotifier $spy;
    private AppointmentRepository $appointments;
    private CustomerRepository $customers;
    private DateTimeImmutable $now;
    private int $taglio;
    private int $colore;
    private int $piega;
    private int $giulia;
    private int $marco;
    private Customer $cliente;
    private FixedClock $clock;
    private ScheduleRepository $schedule;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new FixedClock('2026-12-15 08:00');
        $this->now = $this->clock->now();
        $this->spy = new SpyNotifier();
        $services = new ServiceRepository(self::$db);
        $operators = new OperatorRepository(self::$db);
        $schedule = $this->schedule = new ScheduleRepository(self::$db);
        $this->appointments = new AppointmentRepository(self::$db);
        $this->customers = new CustomerRepository(self::$db);
        $settings = new Settings(self::$db);
        $this->svc = new BookingService(
            self::$db,
            $services,
            $operators,
            new DayContextLoader($operators, $schedule, $this->appointments, 'Europe/Rome'),
            $this->appointments,
            $this->customers,
            new AvailabilityCalculator(),
            $settings,
            $this->spy,
            $this->clock,
            $schedule,
        );

        $this->taglio = $services->save(new Service(null, 'Donna', 'Taglio donna', 45, 2500, true, 1));
        $this->colore = $services->save(new Service(null, 'Donna', 'Colore', 90, 5000, true, 2));
        $this->piega = $services->save(new Service(null, 'Donna', 'Piega', 30, 1800, true, 3));
        $this->giulia = $operators->save(new Operator(null, 'Giulia', null, true, 1, [$this->taglio, $this->colore, $this->piega]));
        $this->marco = $operators->save(new Operator(null, 'Marco', null, true, 2, [$this->taglio]));
        $hours = [];
        for ($d = 2; $d <= 6; $d++) {
            $hours[] = new WeeklyRange($d, '09:00', '19:00');
        }
        $schedule->saveOpeningHours($hours);
        $operators->saveShifts($this->giulia, $hours);
        $operators->saveShifts($this->marco, $hours);

        $id = $this->customers->create(new Customer(null, 'Anna Bianchi', 'anna@example.com', '+393331234567', 'sub-1', $this->now));
        $this->cliente = $this->customers->findById($id);
    }

    private function dt(string $s): DateTimeImmutable
    {
        return new DateTimeImmutable($s, new DateTimeZone('Europe/Rome'));
    }

    private function online(array $services, ?int $op, string $start, ?DateTimeImmutable $now = null): \App\Booking\Appointment
    {
        return $this->svc->bookOnline(new BookingRequest($services, $op, $this->dt($start)), $this->cliente, $now ?? $this->now);
    }

    private function manual(int $op, string $start, array $services = [], ?int $override = null, string $name = 'Sig.ra Rossi', ?string $phone = null, ?string $email = null): ManualAppointment
    {
        return new ManualAppointment($op, $services ?: [$this->taglio], $this->dt($start), $override, $name, $phone, $email, false, null);
    }

    public function test_book_online_sums_durations_and_snapshots_services(): void
    {
        $a = $this->online([$this->taglio, $this->piega], $this->giulia, '2026-12-16 10:00');
        $this->assertSame('11:15', $a->end->format('H:i'));
        $this->assertSame(['Taglio donna', 'Piega'], array_map(fn ($s) => $s->name, $a->services));
        $this->assertSame('web', $a->source);
        $this->assertSame('confirmed', $a->status);
        $this->assertTrue($a->sendEmails);
        $this->assertSame($this->cliente->id, $a->customerId);
        $this->assertSame('Anna Bianchi', $a->customerName);
        $this->assertSame('+393331234567', $a->customerPhone);
        $this->assertSame([Kind::BookingConfirmed, Kind::SalonNewBooking], $this->spy->kinds());
        $this->assertSame('2026-12-15 08:00:00', self::$db->value('SELECT created_at FROM appointments WHERE id = ?', [$a->id]));
        $this->assertEquals($a, $this->appointments->findById($a->id));
    }

    public function test_service_snapshot_survives_service_rename(): void
    {
        $a = $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        self::$db->update('services', ['name' => 'Altro nome', 'active' => 0], ['id' => $this->taglio]);
        $this->assertSame('Taglio donna', $this->appointments->findById($a->id)->services[0]->name);
    }

    public function test_book_online_rejects_taken_slot(): void
    {
        $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        $this->spy->reset();
        try {
            $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
            $this->fail('Atteso SlotUnavailable');
        } catch (SlotUnavailable) {
            $this->assertSame([], $this->spy->kinds());
        }
        $this->assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM appointments'));
    }

    public function test_book_online_rejects_start_off_grid_or_outside_hours(): void
    {
        $this->expectException(SlotUnavailable::class);
        $this->online([$this->taglio], $this->giulia, '2026-12-16 10:07');
    }

    public function test_book_online_without_preference_picks_operator(): void
    {
        $this->online([$this->taglio], $this->giulia, '2026-12-16 15:00');
        $a = $this->online([$this->taglio], null, '2026-12-16 10:00');
        $this->assertSame($this->marco, $a->operatorId);
    }

    public function test_book_online_without_preference_when_only_one_free(): void
    {
        $this->online([$this->taglio], $this->marco, '2026-12-16 10:00');
        $a = $this->online([$this->taglio], null, '2026-12-16 10:00');
        $this->assertSame($this->giulia, $a->operatorId);
    }

    public function test_book_online_rejects_operator_not_capable(): void
    {
        $this->expectException(SlotUnavailable::class);
        $this->online([$this->colore], $this->marco, '2026-12-16 10:00');
    }

    public function test_book_online_rejects_inactive_operator(): void
    {
        self::$db->update('operators', ['active' => 0], ['id' => $this->marco]);
        $this->expectException(SlotUnavailable::class);
        $this->online([$this->taglio], $this->marco, '2026-12-16 10:00');
    }

    public function test_book_online_rejects_inactive_service(): void
    {
        self::$db->update('services', ['active' => 0], ['id' => $this->taglio]);
        $this->expectException(SlotUnavailable::class);
        $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
    }

    public function test_book_online_respects_min_notice(): void
    {
        $this->expectException(SlotUnavailable::class);
        $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00', $this->dt('2026-12-16 09:30'));
    }

    public function test_book_online_rejects_empty_service_list(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->online([], null, '2026-12-16 10:00');
    }

    public function test_book_online_rejects_unknown_service(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->online([9999], null, '2026-12-16 10:00');
    }

    public function test_cancelled_appointment_frees_the_slot(): void
    {
        $a = $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        $this->svc->cancelBySalon($a->id, $this->now);
        $b = $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        $this->assertNotSame($a->id, $b->id);
    }

    public function test_manual_overlap_requires_force(): void
    {
        $web = $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        try {
            $this->svc->createManual($this->manual($this->giulia, '2026-12-16 10:30'), false);
            $this->fail('Atteso OverlapConflict');
        } catch (OverlapConflict $e) {
            $this->assertSame($web->id, $e->conflicts[0]->id);
        }
        $this->assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM appointments'));
        $forced = $this->svc->createManual($this->manual($this->giulia, '2026-12-16 10:30'), true);
        $this->assertSame('manual', $forced->source);
        $this->assertSame(2, (int) self::$db->value('SELECT COUNT(*) FROM appointments'));
    }

    public function test_manual_adjacent_appointment_is_not_a_conflict(): void
    {
        $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        $a = $this->svc->createManual($this->manual($this->giulia, '2026-12-16 10:45'), false);
        $this->assertSame('10:45', $a->start->format('H:i'));
    }

    public function test_manual_duration_override(): void
    {
        $a = $this->svc->createManual($this->manual($this->giulia, '2026-12-16 10:00', [], 60), false);
        $this->assertSame('11:00', $a->end->format('H:i'));
    }

    public function test_manual_with_name_only(): void
    {
        $a = $this->svc->createManual($this->manual($this->giulia, '2026-12-16 10:00'), false);
        $this->assertNull($a->customerId);
        $this->assertSame('Sig.ra Rossi', $a->customerName);
        $this->assertNull($a->customerPhone);
        $this->assertSame([], $this->spy->kinds());
    }

    public function test_manual_links_existing_customer_by_phone_in_any_format(): void
    {
        $a = $this->svc->createManual($this->manual($this->giulia, '2026-12-16 10:00', [], null, 'Anna B.', '333 123 4567'), false);
        $this->assertSame($this->cliente->id, $a->customerId);
        $this->assertSame('+393331234567', $a->customerPhone);
        $this->assertSame('Anna B.', $a->customerName);
    }

    public function test_manual_creates_customer_from_phone(): void
    {
        $a = $this->svc->createManual($this->manual($this->giulia, '2026-12-16 10:00', [], null, 'Luca', '3339998888'), false);
        $this->assertNotNull($a->customerId);
        $this->assertSame('+393339998888', $this->customers->findById($a->customerId)->phone);
    }

    public function test_manual_ignores_unparseable_phone(): void
    {
        $a = $this->svc->createManual($this->manual($this->giulia, '2026-12-16 10:00', [], null, 'Luca', 'abc'), false);
        $this->assertNull($a->customerId);
        $this->assertNull($a->customerPhone);
    }

    public function test_manual_rejects_empty_services_and_unknown_operator(): void
    {
        try {
            $this->svc->createManual(new ManualAppointment($this->giulia, [], $this->dt('2026-12-16 10:00'), 30, 'X', null, null, false, null), false);
            $this->fail('Atteso InvalidArgumentException');
        } catch (InvalidArgumentException) {
        }
        $this->expectException(InvalidArgumentException::class);
        $this->svc->createManual($this->manual(9999, '2026-12-16 10:00'), false);
    }

    public function test_manual_rejects_inactive_service_or_operator(): void
    {
        (new ServiceRepository(self::$db))->setActive($this->piega, false);
        (new OperatorRepository(self::$db))->setActive($this->marco, false);
        foreach ([[$this->giulia, [$this->piega]], [$this->marco, [$this->taglio]]] as [$op, $services]) {
            try {
                $this->svc->createManual($this->manual($op, '2026-12-16 10:00', $services), false);
                $this->fail('Atteso InvalidArgumentException');
            } catch (InvalidArgumentException) {
            }
        }
        $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM appointments'));
    }

    public function test_salon_update_keeps_inactive_service_and_operator_already_in_the_appointment(): void
    {
        $a = $this->online([$this->taglio, $this->piega], $this->giulia, '2026-12-16 10:00');
        $b = $this->svc->createManual($this->manual($this->marco, '2026-12-16 15:00'), false);
        (new ServiceRepository(self::$db))->setActive($this->piega, false);
        (new OperatorRepository(self::$db))->setActive($this->marco, false);

        $u = $this->svc->updateBySalon($a->id, $this->manual($this->giulia, '2026-12-16 11:00', [$this->piega, $this->taglio], 90), false);
        $this->assertSame(['Piega', 'Taglio donna'], array_map(fn ($s) => $s->name, $u->services));
        $this->assertSame('16:00', $this->svc->updateBySalon($b->id, $this->manual($this->marco, '2026-12-16 16:00'), false)->start->format('H:i'));

        // Ma non si aggiunge un servizio disattivato che non c'era, né si sposta su un operatore disattivato.
        foreach ([[$b->id, $this->manual($this->marco, '2026-12-16 16:00', [$this->taglio, $this->piega])], [$a->id, $this->manual($this->marco, '2026-12-16 11:00')]] as [$id, $m]) {
            try {
                $this->svc->updateBySalon($id, $m, false);
                $this->fail('Atteso InvalidArgumentException');
            } catch (InvalidArgumentException) {
            }
        }
    }

    public function test_customer_cancel_before_deadline(): void
    {
        $a = $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        $this->spy->reset();
        $this->svc->cancelByCustomer($a->id, $this->cliente->id, $this->dt('2026-12-15 09:59'));
        $this->assertSame('cancelled', $this->appointments->findById($a->id)->status);
        $this->assertSame('2026-12-15 09:59:00', self::$db->value('SELECT cancelled_at FROM appointments WHERE id = ?', [$a->id]));
        $this->assertSame([Kind::CancelledByCustomer, Kind::SalonCancellation], $this->spy->kinds());
    }

    public function test_customer_cancel_exactly_at_deadline_is_allowed(): void
    {
        $a = $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        $this->svc->cancelByCustomer($a->id, $this->cliente->id, $this->dt('2026-12-15 10:00'));
        $this->assertSame('cancelled', $this->appointments->findById($a->id)->status);
    }

    public function test_customer_cancel_after_deadline_throws(): void
    {
        $a = $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        $this->spy->reset();
        try {
            $this->svc->cancelByCustomer($a->id, $this->cliente->id, $this->dt('2026-12-15 11:00'));
            $this->fail('Atteso CancellationTooLate');
        } catch (CancellationTooLate) {
            $this->assertSame('confirmed', $this->appointments->findById($a->id)->status);
            $this->assertSame([], $this->spy->kinds());
        }
    }

    public function test_customer_cannot_cancel_others_appointment(): void
    {
        $a = $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        $this->expectException(NotFound::class);
        $this->svc->cancelByCustomer($a->id, $this->cliente->id + 1, $this->now);
    }

    public function test_customer_cannot_cancel_twice_or_unknown(): void
    {
        $a = $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        $this->svc->cancelByCustomer($a->id, $this->cliente->id, $this->now);
        try {
            $this->svc->cancelByCustomer($a->id, $this->cliente->id, $this->now);
            $this->fail('Atteso NotFound');
        } catch (NotFound) {
        }
        $this->expectException(NotFound::class);
        $this->svc->cancelByCustomer(9999, $this->cliente->id, $this->now);
    }

    public function test_salon_update_and_cancel_notify_customer(): void
    {
        $a = $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        $this->spy->reset();
        $u = $this->svc->updateBySalon($a->id, $this->manual($this->marco, '2026-12-16 14:00', [$this->taglio, $this->piega], null, 'Anna Bianchi', '3331234567'), false);
        $this->assertSame($this->marco, $u->operatorId);
        $this->assertSame('14:00', $u->start->format('H:i'));
        $this->assertSame('15:15', $u->end->format('H:i'));
        $this->assertCount(2, $u->services);
        $this->assertSame($this->cliente->id, $u->customerId);
        $this->svc->cancelBySalon($a->id, $this->now);
        $this->assertSame([Kind::ChangedBySalon, Kind::CancelledBySalon], $this->spy->kinds());
        $this->assertSame('cancelled', $this->appointments->findById($a->id)->status);
    }

    public function test_salon_update_excludes_itself_from_overlap_but_not_others(): void
    {
        $a = $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        $b = $this->online([$this->taglio], $this->giulia, '2026-12-16 11:00');
        $u = $this->svc->updateBySalon($a->id, $this->manual($this->giulia, '2026-12-16 10:15'), false);
        $this->assertSame('10:15', $u->start->format('H:i'));
        try {
            $this->svc->updateBySalon($a->id, $this->manual($this->giulia, '2026-12-16 10:45'), false);
            $this->fail('Atteso OverlapConflict');
        } catch (OverlapConflict $e) {
            $this->assertSame([$b->id], array_map(fn ($x) => $x->id, $e->conflicts));
        }
    }

    public function test_salon_update_and_cancel_unknown_or_cancelled_throw_not_found(): void
    {
        try {
            $this->svc->updateBySalon(9999, $this->manual($this->giulia, '2026-12-16 10:00'), false);
            $this->fail('Atteso NotFound');
        } catch (NotFound) {
        }
        $a = $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        $this->svc->cancelBySalon($a->id, $this->now);
        $this->expectException(NotFound::class);
        $this->svc->cancelBySalon($a->id, $this->now);
    }

    public function test_repository_queries(): void
    {
        $a = $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        $b = $this->online([$this->taglio], $this->giulia, '2026-12-17 09:00');
        $c = $this->online([$this->taglio], $this->marco, '2026-12-16 09:00');
        $x = $this->online([$this->taglio], $this->marco, '2026-12-16 12:00');
        $this->svc->cancelBySalon($x->id, $this->now);

        $day = $this->appointments->forDay($this->dt('2026-12-16 15:00'));
        $this->assertSame([$c->id, $a->id], array_map(fn ($p) => $p->id, $day));

        $up = $this->appointments->upcomingForCustomer($this->cliente->id, $this->dt('2026-12-16 10:00'));
        $this->assertSame([$a->id, $b->id], array_map(fn ($p) => $p->id, $up));
        $up = $this->appointments->upcomingForCustomer($this->cliente->id, $this->dt('2026-12-16 10:01'));
        $this->assertSame([$b->id], array_map(fn ($p) => $p->id, $up));

        $due = $this->appointments->dueForReminder($this->dt('2026-12-16 09:30'), $this->dt('2026-12-16 10:30'));
        $this->assertSame([$a->id], array_map(fn ($p) => $p->id, $due));
    }

    public function test_salon_update_with_empty_contacts_keeps_customer_link_and_email(): void
    {
        $a = $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        $this->spy->reset();
        $m = new ManualAppointment($this->giulia, [$this->taglio], $this->dt('2026-12-16 11:00'), null, 'Anna Bianchi', null, null, true, null);
        $u = $this->svc->updateBySalon($a->id, $m, false);
        $this->assertSame($this->cliente->id, $u->customerId);
        $this->assertSame('anna@example.com', $u->customerEmail);
        $this->assertSame('+393331234567', $u->customerPhone);
        $up = $this->appointments->upcomingForCustomer($this->cliente->id, $this->now);
        $this->assertSame([$a->id], array_map(fn ($p) => $p->id, $up));
        $this->assertSame([Kind::ChangedBySalon], $this->spy->kinds());
        $this->assertSame('anna@example.com', $this->spy->calls[0][1]->customerEmail);
    }

    public function test_salon_update_of_web_booking_ignores_incoming_contacts(): void
    {
        // U1: telefono ed email di una prenotazione online sono del cliente Google, l'agenda non li cambia.
        $a = $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        $m = new ManualAppointment($this->giulia, [$this->taglio], $this->dt('2026-12-16 10:00'), null, 'Anna B.', '3339998888', 'nuova@example.com', false, null);
        $u = $this->svc->updateBySalon($a->id, $m, false);
        $this->assertSame($this->cliente->id, $u->customerId);
        $this->assertSame('+393331234567', $u->customerPhone);
        $this->assertSame('anna@example.com', $u->customerEmail);
        $this->assertSame('Anna B.', $u->customerName);
        $this->assertFalse($u->sendEmails);
        $card = $this->customers->findById($this->cliente->id);
        $this->assertSame(['+393331234567', 'anna@example.com'], [$card->phone, $card->email]);
    }

    public function test_salon_update_of_manual_appointment_propagates_new_contacts_to_the_customer_card(): void
    {
        $a = $this->svc->createManual($this->manual($this->giulia, '2026-12-16 10:00', phone: '333 111 2222', email: 'vecchia@example.com'), false);
        $m = $this->manual($this->giulia, '2026-12-16 10:00', name: 'Sig.ra Rossi', phone: '333 999 8888', email: 'nuova@example.com');
        $u = $this->svc->updateBySalon($a->id, $m, false);

        $this->assertSame(['+393339998888', 'nuova@example.com'], [$u->customerPhone, $u->customerEmail]);
        $this->assertSame($a->customerId, $u->customerId);
        $card = $this->customers->findById($a->customerId);
        $this->assertSame(['+393339998888', 'nuova@example.com'], [$card->phone, $card->email]);
    }

    public function test_salon_update_of_manual_appointment_with_empty_contacts_clears_them_everywhere(): void
    {
        $a = $this->svc->createManual($this->manual($this->giulia, '2026-12-16 10:00', phone: '333 111 2222', email: 'vecchia@example.com'), false);
        $u = $this->svc->updateBySalon($a->id, $this->manual($this->giulia, '2026-12-16 10:00', phone: null, email: null), false);

        $this->assertNull($u->customerPhone);
        $this->assertNull($u->customerEmail);
        $this->assertSame($a->customerId, $u->customerId, 'il collegamento alla scheda resta');
        $card = $this->customers->findById($a->customerId);
        $this->assertSame([null, null], [$card->phone, $card->email]);
    }

    public function test_salon_update_of_manual_appointment_never_touches_a_google_customer_card(): void
    {
        // R22: la scheda di un cliente Google non si modifica mai dall'agenda, né svuotata né sovrascritta.
        // I contatti dell'appuntamento manuale invece seguono la scheda dell'agenda (U1).
        $a = $this->svc->createManual($this->manual($this->giulia, '2026-12-16 10:00', phone: '333 123 4567'), false);
        $this->assertSame($this->cliente->id, $a->customerId);

        $u = $this->svc->updateBySalon($a->id, $this->manual($this->giulia, '2026-12-16 10:00', phone: null, email: null), false);
        $this->assertSame([null, null], [$u->customerPhone, $u->customerEmail]);
        $card = $this->customers->findById($this->cliente->id);
        $this->assertSame(['+393331234567', 'anna@example.com'], [$card->phone, $card->email]);

        $u = $this->svc->updateBySalon($a->id, $this->manual($this->giulia, '2026-12-16 10:00', phone: '333 999 8888', email: 'anna.nuova@example.com'), false);
        $this->assertSame(['+393339998888', 'anna.nuova@example.com'], [$u->customerPhone, $u->customerEmail]);
        $card = $this->customers->findById($this->cliente->id);
        $this->assertSame(['+393331234567', 'anna@example.com', 'Anna Bianchi'], [$card->phone, $card->email, $card->name]);
    }

    public function test_salon_move_keeps_historical_snapshot_and_duration(): void
    {
        $a = $this->online([$this->taglio, $this->piega], $this->giulia, '2026-12-16 10:00');
        self::$db->update('services', ['name' => 'Taglio rinominato', 'duration_min' => 90, 'price_from_cents' => 9900], ['id' => $this->taglio]);
        $u = $this->svc->updateBySalon($a->id, $this->manual($this->giulia, '2026-12-16 14:00', [$this->piega, $this->taglio], null, 'Anna Bianchi'), false);
        $this->assertSame('15:15', $u->end->format('H:i'));
        $this->assertSame(['Taglio donna', 'Piega'], array_map(fn ($s) => $s->name, $u->services));
        $this->assertSame(2500, $u->services[0]->priceFromCents);
    }

    public function test_salon_update_with_changed_services_or_override_resnapshots(): void
    {
        $a = $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        self::$db->update('services', ['name' => 'Taglio rinominato', 'duration_min' => 60], ['id' => $this->taglio]);
        $u = $this->svc->updateBySalon($a->id, $this->manual($this->giulia, '2026-12-16 10:00', [$this->taglio, $this->piega]), false);
        $this->assertSame(['Taglio rinominato', 'Piega'], array_map(fn ($s) => $s->name, $u->services));
        $this->assertSame('11:30', $u->end->format('H:i'));
        $o = $this->svc->updateBySalon($a->id, $this->manual($this->giulia, '2026-12-16 10:00', [$this->taglio, $this->piega], 20), false);
        $this->assertSame('10:20', $o->end->format('H:i'));
    }

    public function test_manual_created_at_comes_from_the_injected_clock(): void
    {
        $this->clock->set('2026-12-15 07:42:13');
        $a = $this->svc->createManual($this->manual($this->giulia, '2026-12-16 10:00'), false);
        $this->assertSame('2026-12-15 07:42:13', self::$db->value('SELECT created_at FROM appointments WHERE id = ?', [$a->id]));
    }

    /**
     * Chi sposta un appuntamento a un altro operatore blocca anche il vecchio: altrimenti una disdetta del cliente
     * (che blocca il vecchio operatore) e lo spostamento procedono insieme sulla stessa riga.
     */
    public function test_salon_move_to_another_operator_waits_for_the_lock_on_the_old_operator(): void
    {
        $a = $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        $this->assertLockedOperatorBlocks($this->giulia, function () use ($a): void {
            $this->svc->updateBySalon($a->id, $this->manual($this->marco, '2026-12-16 14:00'), false);
        });
        $this->assertSame($this->giulia, $this->appointments->findById($a->id)->operatorId);
    }

    public function test_salon_move_waits_for_the_lock_on_the_new_operator(): void
    {
        $a = $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        $this->assertLockedOperatorBlocks($this->marco, function () use ($a): void {
            $this->svc->updateBySalon($a->id, $this->manual($this->marco, '2026-12-16 14:00'), false);
        });
    }

    public function test_salon_cancel_waits_for_the_lock_on_the_operator(): void
    {
        $a = $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        $this->assertLockedOperatorBlocks($this->giulia, function () use ($a): void {
            $this->svc->cancelBySalon($a->id, $this->now);
        });
        $this->assertSame('confirmed', $this->appointments->findById($a->id)->status);
    }

    /** Un'altra connessione tiene il blocco sull'operatore: $action deve fermarsi in attesa (qui: timeout di 1 s). */
    private function assertLockedOperatorBlocks(int $operatorId, callable $action): void
    {
        $other = \App\Db\Database::connect(self::dsn(self::databaseName()), self::env('TEST_DB_USER', 'booking'), self::env('TEST_DB_PASS', 'booking'));
        $other->pdo()->beginTransaction();
        $other->all('SELECT id FROM operators WHERE id = ? FOR UPDATE', [$operatorId]);
        self::$db->exec('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $action();
            $this->fail("Atteso il blocco sull'operatore $operatorId");
        } catch (\PDOException $e) {
            $this->assertStringContainsString('1205', $e->getMessage()); // Lock wait timeout exceeded
        } finally {
            self::$db->exec('SET SESSION innodb_lock_wait_timeout = DEFAULT');
            $other->pdo()->rollBack();
        }
    }

    public function test_manual_inside_a_salon_or_own_operator_block_requires_force(): void
    {
        // U2: un blocco o una chiusura è un conflitto come una sovrapposizione.
        $lunch = $this->schedule->addClosure(new Closure(null, null, $this->dt('2026-12-16 12:00'), $this->dt('2026-12-16 13:00'), 'Pranzo'));
        $doctor = $this->schedule->addClosure(new Closure(null, $this->giulia, $this->dt('2026-12-16 15:00'), $this->dt('2026-12-16 16:00'), 'Medico'));
        $this->schedule->addClosure(new Closure(null, $this->marco, $this->dt('2026-12-16 09:00'), $this->dt('2026-12-16 10:00'), 'Marco fuori'));

        foreach (['2026-12-16 12:30' => $lunch, '2026-12-16 14:30' => $doctor] as $start => $blockId) {
            try {
                $this->svc->createManual($this->manual($this->giulia, $start), false);
                $this->fail('Atteso OverlapConflict per ' . $start);
            } catch (OverlapConflict $e) {
                $this->assertSame([], $e->conflicts);
                $this->assertSame([$blockId], array_map(fn (Closure $c) => $c->id, $e->blocks));
            }
        }
        $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM appointments'));

        // Il blocco di un altro operatore e un blocco adiacente non sono conflitti; con force si inserisce comunque.
        $this->svc->createManual($this->manual($this->giulia, '2026-12-16 09:00'), false);
        $this->svc->createManual($this->manual($this->giulia, '2026-12-16 13:00'), false);
        $forced = $this->svc->createManual($this->manual($this->giulia, '2026-12-16 12:30'), true);
        $this->assertSame('12:30', $forced->start->format('H:i'));
    }

    public function test_conflict_reports_both_overlapping_appointments_and_blocks(): void
    {
        $web = $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        $block = $this->schedule->addClosure(new Closure(null, null, $this->dt('2026-12-16 10:30'), $this->dt('2026-12-18 00:00'), 'Ferie'));
        try {
            $this->svc->createManual($this->manual($this->giulia, '2026-12-16 10:15'), false);
            $this->fail('Atteso OverlapConflict');
        } catch (OverlapConflict $e) {
            $this->assertSame([$web->id], array_map(fn ($a) => $a->id, $e->conflicts));
            $this->assertSame([$block], array_map(fn (Closure $c) => $c->id, $e->blocks));
        }
    }

    public function test_salon_move_into_a_block_requires_force(): void
    {
        $a = $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        $block = $this->schedule->addClosure(new Closure(null, $this->marco, $this->dt('2026-12-16 14:00'), $this->dt('2026-12-16 15:00'), null));
        try {
            $this->svc->updateBySalon($a->id, $this->manual($this->marco, '2026-12-16 14:30'), false);
            $this->fail('Atteso OverlapConflict');
        } catch (OverlapConflict $e) {
            $this->assertSame([$block], array_map(fn (Closure $c) => $c->id, $e->blocks));
        }
        $this->assertSame('10:00', $this->appointments->findById($a->id)->start->format('H:i'));
        $this->assertSame('14:30', $this->svc->updateBySalon($a->id, $this->manual($this->marco, '2026-12-16 14:30'), true)->start->format('H:i'));
    }

    public function test_salon_move_records_when_the_start_changed(): void
    {
        // U3: il momento dello spostamento riarma il promemoria (ReminderScheduler).
        $a = $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        $this->clock->set('2026-12-15 09:10:00');
        $this->svc->updateBySalon($a->id, $this->manual($this->giulia, '2026-12-16 10:00', name: 'Anna Bianchi'), false);
        $this->assertNull(self::$db->value('SELECT rescheduled_at FROM appointments WHERE id = ?', [$a->id]));

        $this->clock->set('2026-12-15 09:20:00');
        $moved = $this->svc->updateBySalon($a->id, $this->manual($this->giulia, '2026-12-16 11:00', name: 'Anna Bianchi'), false);
        $this->assertSame('2026-12-15 09:20:00', $moved->rescheduledAt?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-15 08:00:00', $moved->createdAt?->format('Y-m-d H:i:s'));
    }

    /** Spostato da un'altra richiesta tra la lettura e il blocco: si ricomincia bloccando l'operatore nuovo. */
    public function test_cancel_retries_when_the_appointment_moved_before_the_lock(): void
    {
        $a = $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        $this->spy->reset();
        $attempts = [];
        $this->svc->onBeforeLock(function (int $attempt) use ($a, &$attempts): void {
            $attempts[] = $attempt;
            if ($attempt === 1) {
                self::$db->update('appointments', ['operator_id' => $this->marco], ['id' => $a->id]);
            }
        });

        $this->svc->cancelBySalon($a->id, $this->now);

        $this->assertSame([1, 2], $attempts);
        $this->assertSame('cancelled', $this->appointments->findById($a->id)->status);
        $this->assertSame([Kind::CancelledBySalon], $this->spy->kinds());
    }

    public function test_gives_up_when_the_appointment_keeps_moving(): void
    {
        $a = $this->online([$this->taglio], $this->giulia, '2026-12-16 10:00');
        $this->spy->reset();
        $this->svc->onBeforeLock(function (int $attempt) use ($a): void {
            self::$db->update('appointments', ['operator_id' => $attempt % 2 === 1 ? $this->marco : $this->giulia], ['id' => $a->id]);
        });

        try {
            $this->svc->cancelBySalon($a->id, $this->now);
            $this->fail('Atteso RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertNotInstanceOf(NotFound::class, $e);
        }
        $this->assertSame('confirmed', $this->appointments->findById($a->id)->status);
        $this->assertSame([], $this->spy->calls);
    }
}

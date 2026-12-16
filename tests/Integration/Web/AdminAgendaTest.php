<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Catalog\OperatorRepository;
use App\Catalog\WeeklyRange;
use App\Customers\Customer;
use App\Customers\CustomerRepository;
use App\Http\Response;
use App\Notify\Kind;
use App\Security\Role;
use Tests\Support\SpyNotifier;
use Tests\Support\WebTestCase;

final class AdminAgendaTest extends WebTestCase
{
    private const DAY = '2026-12-16'; // mercoledì, aperto 09-19

    /** @var array{taglio:int, colore:int, piega:int, giulia:int, marco:int} */
    private array $ids;
    private SpyNotifier $spy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->spy = new SpyNotifier();
        $this->app()->useNotifier($this->spy);
        $this->ids = $this->seedSalon();
    }

    /** @return array<string,mixed> */
    private function json(Response $r, int $status = 200): array
    {
        $this->assertSame($status, $r->status, $r->body);
        $this->assertStringStartsWith('application/json', $r->headers['Content-Type'] ?? '');

        return json_decode($r->body, true, 512, JSON_THROW_ON_ERROR);
    }

    /** Chiamata JSON come quella di agenda.js, con il token CSRF nell'header. */
    private function api(string $method, string $path, array $data = [], bool $withCsrf = true): Response
    {
        $headers = ['Content-Type' => 'application/json'];
        if ($withCsrf) {
            $headers['X-CSRF-Token'] = $this->csrf();
        }

        return $this->request($method, $path, $data, $headers);
    }

    private function insertAppointment(
        string $start,
        int $minutes = 45,
        string $source = 'web',
        string $status = 'confirmed',
        ?int $operatorId = null,
        ?string $phone = '+393331234567',
        ?string $email = 'anna@example.com',
        string $name = 'Anna Rossi',
    ): int {
        $startAt = new \DateTimeImmutable($start);

        return $this->app()->appointments()->insert([
            'operator_id' => $operatorId ?? $this->ids['giulia'],
            'customer_id' => null,
            'customer_name' => $name,
            'customer_phone' => $phone,
            'customer_email' => $email,
            'start_at' => $startAt->format('Y-m-d H:i:s'),
            'end_at' => $startAt->modify('+' . $minutes . ' minutes')->format('Y-m-d H:i:s'),
            'source' => $source,
            'status' => $status,
            'send_emails' => 1,
            'notes' => null,
            'created_at' => '2026-12-01 10:00:00',
        ], [['service_id' => $this->ids['taglio'], 'name' => 'Taglio donna', 'duration_min' => 45, 'price_from_cents' => 2500]]);
    }

    /** @return array<string,mixed> */
    private function manualBody(array $overrides = []): array
    {
        return $overrides + [
            'operatorId' => $this->ids['giulia'],
            'serviceIds' => [$this->ids['taglio']],
            'date' => self::DAY,
            'time' => '10:00',
            'customerName' => 'Carla Verdi',
            'phone' => '333 765 4321',
            'email' => '',
            'sendEmails' => false,
            'notes' => 'Al telefono',
            'force' => false,
        ];
    }

    /** @return array<string,mixed> */
    private function day(string $date = self::DAY): array
    {
        return $this->json($this->request('GET', '/admin/api/day?date=' . $date));
    }

    /** @return array<string,mixed> */
    private function appointmentIn(array $day, int $id): array
    {
        foreach ($day['appointments'] as $a) {
            if ($a['id'] === $id) {
                return $a;
            }
        }
        $this->fail("Appuntamento $id assente");
    }

    public function test_day_requires_owner_login(): void
    {
        $this->json($this->request('GET', '/admin/api/day?date=' . self::DAY), 401);
        $this->assertSame(401, $this->api('POST', '/admin/api/appointments', $this->manualBody())->status);
        $id = $this->insertAppointment(self::DAY . ' 10:00', source: 'manual');
        $this->assertSame(401, $this->api('PUT', '/admin/api/appointments/' . $id, $this->manualBody(['time' => '15:00']))->status);
        $this->assertSame('2026-12-16 10:00:00', self::$db->value('SELECT start_at FROM appointments WHERE id = ?', [$id]));
        $this->assertSame(401, $this->api('DELETE', '/admin/api/appointments/1')->status);
        $this->assertSame(401, $this->api('POST', '/admin/api/blocks', [])->status);
        $block = $this->app()->schedule()->addClosure(new \App\Schedule\Closure(
            null, null, new \DateTimeImmutable(self::DAY . ' 12:00'), new \DateTimeImmutable(self::DAY . ' 13:00'), null
        ));
        $this->assertSame(401, $this->api('DELETE', '/admin/api/blocks/' . $block)->status);
        $this->assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM closures'));
        $this->assertSame(401, $this->request('GET', '/admin/api/customers?q=an')->status);

        $page = $this->request('GET', '/admin');
        $this->assertSame(302, $page->status);
        $this->assertSame('/admin/login', $page->headers['Location']);
    }

    public function test_agenda_page_renders_with_base_path_and_csrf(): void
    {
        $this->loginAdmin(Role::Owner);

        $r = $this->request('GET', '/admin?date=' . self::DAY);

        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('data-base-path=""', $r->body);
        $this->assertStringContainsString('data-csrf="' . $this->csrf() . '"', $r->body);
        $this->assertStringContainsString('data-date="' . self::DAY . '"', $r->body);
        $this->assertStringContainsString('/assets/js/agenda.js', $r->body);
        $this->assertStringContainsString('Blocca fascia', $r->body);
        $this->assertStringContainsString('Esci', $r->body);
        $this->assertStringContainsString('Taglio donna', $r->body, 'catalogo servizi incorporato nella pagina');

        $default = $this->request('GET', '/admin?date=nonsense');
        $this->assertStringContainsString('data-date="2026-12-15"', $default->body, 'data non valida → oggi');
    }

    public function test_day_lists_appointments_and_blocks(): void
    {
        $this->loginAdmin(Role::Owner);
        $web = $this->insertAppointment(self::DAY . ' 10:00');
        $manual = $this->insertAppointment(self::DAY . ' 11:00', 30, 'manual', operatorId: $this->ids['marco'], phone: null, email: null, name: 'Bea');
        $this->insertAppointment(self::DAY . ' 12:00', status: 'cancelled', name: 'Cancellata');
        $this->insertAppointment('2026-12-17 10:00', name: 'Altro giorno');
        $blockId = $this->json($this->api('POST', '/admin/api/blocks', [
            'operatorId' => $this->ids['marco'], 'date' => self::DAY, 'start' => '15:00', 'end' => '16:30', 'reason' => 'Dentista',
        ]), 201)['id'];

        $day = $this->day();

        $this->assertSame(self::DAY, $day['date']);
        $this->assertSame([
            ['id' => $this->ids['giulia'], 'name' => 'Giulia', 'breaks' => []],
            ['id' => $this->ids['marco'], 'name' => 'Marco', 'breaks' => []],
        ], $day['operators']);
        $this->assertSame(['start' => '09:00', 'end' => '19:00'], $day['range']);
        $this->assertSame([$web, $manual], array_column($day['appointments'], 'id'), 'esclude cancellati e altri giorni');

        $a = $this->appointmentIn($day, $web);
        $this->assertSame($this->ids['giulia'], $a['operatorId']);
        $this->assertSame('10:00', $a['start']);
        $this->assertSame('10:45', $a['end']);
        $this->assertSame('Anna Rossi', $a['customerName']);
        $this->assertSame('+393331234567', $a['phone']);
        $this->assertSame('anna@example.com', $a['email']);
        $this->assertSame([['id' => $this->ids['taglio'], 'name' => 'Taglio donna']], $a['services']);
        $this->assertSame('web', $a['source']);
        $this->assertTrue($a['sendEmails']);
        $this->assertNull($a['notes']);
        $this->assertFalse($a['outsideShift']);

        $b = $this->appointmentIn($day, $manual);
        $this->assertSame('manual', $b['source']);
        $this->assertNull($b['phone']);
        $this->assertNull($b['whatsappUrl']);

        $this->assertSame([[
            'id' => $blockId, 'operatorId' => $this->ids['marco'], 'start' => '15:00', 'end' => '16:30', 'reason' => 'Dentista',
            'multiDay' => false, 'from' => self::DAY . ' 15:00', 'to' => self::DAY . ' 16:30',
        ]], $day['blocks']);
    }

    public function test_day_range_defaults_when_closed_and_rejects_bad_date(): void
    {
        $this->loginAdmin(Role::Owner);

        $sunday = $this->day('2026-12-20');
        $this->assertSame(['start' => '09:00', 'end' => '19:00'], $sunday['range']);
        $this->assertSame([], $sunday['appointments']);

        $this->json($this->request('GET', '/admin/api/day?date=2026-02-30'), 422);
    }

    public function test_day_flags_appointment_outside_current_shift(): void
    {
        $this->loginAdmin(Role::Owner);
        $inside = $this->insertAppointment(self::DAY . ' 10:00');
        $outside = $this->insertAppointment(self::DAY . ' 17:00');
        // Il titolare riduce il turno del mercoledì di Giulia dopo la prenotazione.
        $hours = [];
        foreach ([2, 4, 5, 6] as $d) {
            $hours[] = new WeeklyRange($d, '09:00', '19:00');
        }
        $hours[] = new WeeklyRange(3, '09:00', '13:00');
        (new OperatorRepository(self::$db))->saveShifts($this->ids['giulia'], $hours);

        $day = $this->day();

        $this->assertFalse($this->appointmentIn($day, $inside)['outsideShift']);
        $this->assertTrue($this->appointmentIn($day, $outside)['outsideShift'], 'resta visibile e segnalato');
    }

    public function test_create_overlap_returns_409_then_force_creates(): void
    {
        $this->loginAdmin(Role::Owner);
        $existing = $this->insertAppointment(self::DAY . ' 10:00', name: 'Anna Rossi');

        $conflict = $this->json($this->api('POST', '/admin/api/appointments', $this->manualBody(['time' => '10:30'])), 409);
        $this->assertSame([[
            'id' => $existing, 'customerName' => 'Anna Rossi', 'start' => '10:00', 'end' => '10:45',
            'from' => '2026-12-16 10:00', 'to' => '2026-12-16 10:45',
        ]], $conflict['conflicts']);
        $this->assertSame([], $conflict['blocks']);
        $this->assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM appointments'));

        $created = $this->json($this->api('POST', '/admin/api/appointments', $this->manualBody(['time' => '10:30', 'force' => true])), 201);
        $this->assertSame('Carla Verdi', $created['customerName']);
        $this->assertSame('10:30', $created['start']);
        $this->assertSame('11:15', $created['end']);
        $this->assertSame('manual', $created['source']);
        $this->assertSame('+393337654321', $created['phone']);
        $this->assertSame('Al telefono', $created['notes']);
        $this->assertFalse($created['sendEmails']);
        $this->assertSame(2, (int) self::$db->value("SELECT COUNT(*) FROM appointments WHERE status = 'confirmed'"));
        $this->assertSame([], $this->spy->calls, 'senza email nessuna notifica');
    }

    public function test_create_inside_a_block_returns_409_with_blocks_then_force_creates(): void
    {
        // U2: dentro un blocco o una chiusura → 409 con `blocks`; agenda.js chiede conferma e rinvia con force.
        $this->loginAdmin(Role::Owner);
        $block = $this->json($this->api('POST', '/admin/api/blocks', [
            'operatorId' => $this->ids['giulia'], 'date' => self::DAY, 'start' => '10:00', 'end' => '11:00', 'reason' => 'Corso',
        ]), 201);

        $conflict = $this->json($this->api('POST', '/admin/api/appointments', $this->manualBody(['time' => '10:30'])), 409);
        $this->assertSame([], $conflict['conflicts']);
        $this->assertSame([[
            'id' => $block['id'], 'start' => '10:00', 'end' => '11:00', 'reason' => 'Corso',
            'from' => '2026-12-16 10:00', 'to' => '2026-12-16 11:00',
        ]], $conflict['blocks']);
        $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM appointments'));

        $this->json($this->api('POST', '/admin/api/appointments', $this->manualBody(['time' => '10:30', 'force' => true])), 201);
    }

    public function test_update_into_a_salon_closure_returns_409_with_blocks_clipped_to_the_day(): void
    {
        $this->loginAdmin(Role::Owner);
        $id = $this->insertAppointment(self::DAY . ' 10:00', source: 'manual');
        $closure = (new \App\Schedule\ScheduleRepository(self::$db))->addClosure(new \App\Schedule\Closure(
            null, null, new \DateTimeImmutable('2026-12-15 12:00'), new \DateTimeImmutable('2026-12-17 12:00'), null
        ));

        $conflict = $this->json($this->api('PUT', '/admin/api/appointments/' . $id, $this->manualBody(['time' => '16:00', 'customerName' => 'Anna Rossi'])), 409);
        $this->assertSame([[
            'id' => $closure, 'start' => '00:00', 'end' => '24:00', 'reason' => null,
            'from' => '2026-12-15 12:00', 'to' => '2026-12-17 12:00',
        ]], $conflict['blocks']);
        $this->assertSame([], $this->spy->calls);
    }

    public function test_409_for_an_appointment_across_midnight_shows_the_block_on_both_days(): void
    {
        $this->loginAdmin(Role::Owner);
        $closure = (new \App\Schedule\ScheduleRepository(self::$db))->addClosure(new \App\Schedule\Closure(
            null, null, new \DateTimeImmutable('2026-12-16 23:00'), new \DateTimeImmutable('2026-12-17 01:00'), 'Inventario'
        ));

        $conflict = $this->json($this->api('POST', '/admin/api/appointments', $this->manualBody([
            'time' => '23:30', 'durationMinutes' => 60,
        ])), 409);
        $this->assertSame([[
            'id' => $closure, 'start' => '23:00', 'end' => '01:00', 'reason' => 'Inventario',
            'from' => '2026-12-16 23:00', 'to' => '2026-12-17 01:00',
        ]], $conflict['blocks']);
    }

    public function test_update_without_contact_keys_keeps_them_and_empty_values_clear_them(): void
    {
        // U1: chiave assente = invariato; chiave presente e vuota = cancellato (agenda.js le manda sempre).
        $this->loginAdmin(Role::Owner);
        $id = $this->insertAppointment(self::DAY . ' 10:00', source: 'manual');
        $body = $this->manualBody(['customerName' => 'Anna Rossi']);
        unset($body['phone'], $body['email']);

        $kept = $this->json($this->api('PUT', '/admin/api/appointments/' . $id, $body), 200);
        $this->assertSame(['+393331234567', 'anna@example.com'], [$kept['phone'], $kept['email']]);

        $cleared = $this->json($this->api('PUT', '/admin/api/appointments/' . $id, $body + ['phone' => '', 'email' => '']), 200);
        $this->assertSame([null, null], [$cleared['phone'], $cleared['email']]);
    }

    public function test_create_validation_errors(): void
    {
        $this->loginAdmin(Role::Owner);

        $errors = $this->json($this->api('POST', '/admin/api/appointments', $this->manualBody([
            'customerName' => '  ',
            'serviceIds' => [],
            'phone' => 'abc',
        ])), 422)['errors'];
        $this->assertSame('Inserisci il nome del cliente.', $errors['customerName']);
        $this->assertSame('Scegli almeno un servizio.', $errors['serviceIds']);
        $this->assertSame('Numero di telefono non valido.', $errors['phone']);

        $errors = $this->json($this->api('POST', '/admin/api/appointments', $this->manualBody([
            'durationMinutes' => 7,
            'email' => 'non-una-email',
            'time' => '25:00',
            'operatorId' => 999,
        ])), 422)['errors'];
        $this->assertArrayHasKey('durationMinutes', $errors);
        $this->assertArrayHasKey('email', $errors);
        $this->assertArrayHasKey('time', $errors);
        $this->assertArrayHasKey('operatorId', $errors);

        foreach ([0, 605, 'abc'] as $bad) {
            $errors = $this->json($this->api('POST', '/admin/api/appointments', $this->manualBody(['durationMinutes' => $bad])), 422)['errors'];
            $this->assertArrayHasKey('durationMinutes', $errors, var_export($bad, true));
        }
        $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM appointments'));

        $ok = $this->json($this->api('POST', '/admin/api/appointments', $this->manualBody(['durationMinutes' => 60, 'phone' => ''])), 201);
        $this->assertSame('11:00', $ok['end']);
        $this->assertNull($ok['phone']);
    }

    public function test_create_rejects_inactive_service_and_operator_but_update_keeps_existing_ones(): void
    {
        $this->loginAdmin(Role::Owner);
        $id = $this->insertAppointment(self::DAY . ' 10:00', source: 'manual', operatorId: $this->ids['marco']);
        $this->app()->services()->setActive($this->ids['taglio'], false);
        $this->app()->operators()->setActive($this->ids['marco'], false);

        $errors = $this->json($this->api('POST', '/admin/api/appointments', $this->manualBody()), 422)['errors'];
        $this->assertSame('Servizio non più disponibile.', $errors['serviceIds']);
        $errors = $this->json($this->api('POST', '/admin/api/appointments', $this->manualBody([
            'operatorId' => $this->ids['marco'], 'serviceIds' => [$this->ids['piega']],
        ])), 422)['errors'];
        $this->assertSame('Operatore non più attivo.', $errors['operatorId']);
        $this->assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM appointments'));

        $updated = $this->json($this->api('PUT', '/admin/api/appointments/' . $id, $this->manualBody([
            'operatorId' => $this->ids['marco'], 'time' => '11:00', 'customerName' => 'Anna Rossi',
        ])), 200);
        $this->assertSame('11:00', $updated['start']);
    }

    public function test_create_without_csrf_is_forbidden(): void
    {
        $this->loginAdmin(Role::Owner);

        $this->assertSame(403, $this->api('POST', '/admin/api/appointments', $this->manualBody(), false)->status);
        $this->assertSame(403, $this->request('POST', '/admin/api/appointments', $this->manualBody(), [
            'Content-Type' => 'application/json', 'X-CSRF-Token' => 'sbagliato',
        ])->status);
        $id = $this->insertAppointment(self::DAY . ' 10:00');
        $this->assertSame(403, $this->api('PUT', '/admin/api/appointments/' . $id, $this->manualBody(), false)->status);
        $this->assertSame(403, $this->api('DELETE', '/admin/api/appointments/' . $id, [], false)->status);
        $this->assertSame(403, $this->api('POST', '/admin/api/blocks', [], false)->status);
        $this->assertSame(403, $this->api('DELETE', '/admin/api/blocks/1', [], false)->status);
        $this->assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM appointments WHERE status = 'confirmed'"));
    }

    public function test_create_with_email_sends_confirmation(): void
    {
        $this->loginAdmin(Role::Owner);

        $created = $this->json($this->api('POST', '/admin/api/appointments', $this->manualBody([
            'email' => 'carla@example.com', 'sendEmails' => true,
        ])), 201);

        $this->assertSame([Kind::BookingConfirmed], $this->spy->kinds());
        $this->assertSame($created['id'], $this->spy->calls[0][1]->id);

        $this->spy->reset();
        $this->json($this->api('POST', '/admin/api/appointments', $this->manualBody([
            'time' => '15:00', 'email' => 'carla@example.com', 'sendEmails' => false,
        ])), 201);
        $this->assertSame([], $this->spy->calls, 'casella non spuntata: nessuna email');
    }

    public function test_update_web_appointment_notifies_customer(): void
    {
        $this->loginAdmin(Role::Owner);
        $id = $this->insertAppointment(self::DAY . ' 10:00');

        $updated = $this->json($this->api('PUT', '/admin/api/appointments/' . $id, $this->manualBody([
            'time' => '14:00', 'customerName' => 'Anna Rossi', 'phone' => '+393331234567', 'email' => 'anna@example.com', 'sendEmails' => true,
        ])), 200);

        $this->assertSame('14:00', $updated['start']);
        $this->assertSame('web', $updated['source'], 'resta una prenotazione online');
        $this->assertSame([Kind::ChangedBySalon], $this->spy->kinds(), 'una sola notifica, nessun doppione');

        $this->json($this->api('PUT', '/admin/api/appointments/999', $this->manualBody()), 404);

        $this->spy->reset();
        $this->assertSame(204, $this->api('DELETE', '/admin/api/appointments/' . $id)->status);
        $this->assertSame('cancelled', self::$db->value('SELECT status FROM appointments WHERE id = ?', [$id]));
        $this->assertSame([Kind::CancelledBySalon], $this->spy->kinds());
        $this->assertSame(404, $this->api('DELETE', '/admin/api/appointments/' . $id)->status);
    }

    public function test_update_of_web_booking_ignores_contacts_and_flags_them_locked(): void
    {
        // U1: sulle prenotazioni online telefono ed email non si cambiano dall'agenda (nemmeno un valore non valido blocca).
        $this->loginAdmin(Role::Owner);
        $id = $this->insertAppointment(self::DAY . ' 10:00');
        $manual = $this->insertAppointment(self::DAY . ' 15:00', source: 'manual', name: 'Bea');

        $updated = $this->json($this->api('PUT', '/admin/api/appointments/' . $id, $this->manualBody([
            'customerName' => 'Anna Rossi', 'phone' => 'abc', 'email' => '',
        ])), 200);
        $this->assertSame('+393331234567', $updated['phone']);
        $this->assertSame('anna@example.com', $updated['email']);
        $this->assertTrue($updated['contactsLocked']);

        $day = $this->day();
        $this->assertTrue($this->appointmentIn($day, $id)['contactsLocked']);
        $this->assertFalse($this->appointmentIn($day, $manual)['contactsLocked']);
    }

    public function test_update_of_manual_appointment_with_empty_phone_clears_it(): void
    {
        $this->loginAdmin(Role::Owner);
        $id = $this->insertAppointment(self::DAY . ' 10:00', source: 'manual');

        $updated = $this->json($this->api('PUT', '/admin/api/appointments/' . $id, $this->manualBody([
            'customerName' => 'Anna Rossi', 'phone' => '', 'email' => '',
        ])), 200);
        $this->assertNull($updated['phone']);
        $this->assertNull($updated['email']);
        $this->assertFalse($updated['contactsLocked']);
    }

    public function test_update_overlap_returns_409(): void
    {
        $this->loginAdmin(Role::Owner);
        $this->insertAppointment(self::DAY . ' 10:00', name: 'Anna Rossi');
        $id = $this->insertAppointment(self::DAY . ' 14:00', name: 'Bea');

        $conflict = $this->json($this->api('PUT', '/admin/api/appointments/' . $id, $this->manualBody(['time' => '10:15', 'customerName' => 'Bea'])), 409);
        $this->assertSame('Anna Rossi', $conflict['conflicts'][0]['customerName']);
        $this->assertSame([], $this->spy->calls);
    }

    public function test_whatsapp_url_present_with_phone(): void
    {
        $this->loginAdmin(Role::Owner);
        $id = $this->insertAppointment(self::DAY . ' 10:00', phone: '333 123 4567');

        $url = $this->appointmentIn($this->day(), $id)['whatsappUrl'];

        $this->assertStringStartsWith('https://wa.me/393331234567?text=', $url);
        $this->assertStringContainsString(rawurlencode('Salone Rosa'), $url);
    }

    public function test_customer_search_suggests_by_name(): void
    {
        $this->loginAdmin(Role::Owner);
        $customers = new CustomerRepository(self::$db);
        $anna = $customers->create(new Customer(null, 'Anna Rossi', 'anna@example.com', '+393331234567', null, null));
        $customers->create(new Customer(null, 'Bea Neri', null, '+393339999999', null, null));
        for ($i = 0; $i < 12; $i++) {
            $customers->create(new Customer(null, 'Zoe ' . $i, null, null, null, null));
        }

        $found = $this->json($this->request('GET', '/admin/api/customers?q=ann'))['customers'];
        $this->assertSame([['id' => $anna, 'name' => 'Anna Rossi', 'phone' => '+393331234567', 'email' => 'anna@example.com']], $found);

        $this->assertCount(10, $this->json($this->request('GET', '/admin/api/customers?q=zoe'))['customers']);
        $this->assertSame([], $this->json($this->request('GET', '/admin/api/customers?q=a'))['customers'], 'almeno 2 caratteri');
    }

    public function test_block_creation_hides_slots_from_public_api(): void
    {
        $this->loginAdmin(Role::Owner);
        $slots = fn (): array => array_column(
            $this->json($this->request('GET', '/api/slots?services=' . $this->ids['taglio'] . '&operator=any&date=' . self::DAY))['slots'],
            'start'
        );
        $this->assertContains('10:00', $slots());

        $block = $this->json($this->api('POST', '/admin/api/blocks', [
            'operatorId' => null, 'date' => self::DAY, 'start' => '10:00', 'end' => '11:00', 'reason' => 'Riunione',
        ]), 201);
        $this->assertNull($block['operatorId']);

        $this->assertNotContains('10:00', $slots());
        $this->assertNotContains('10:30', $slots());
        $this->assertContains('11:00', $slots());

        $this->assertSame(204, $this->api('DELETE', '/admin/api/blocks/' . $block['id'])->status);
        $this->assertContains('10:00', $slots());
    }

    public function test_block_validation_errors(): void
    {
        $this->loginAdmin(Role::Owner);

        foreach ([
            ['start' => '11:00', 'end' => '10:00'],
            ['start' => '10:00', 'end' => '10:00'],
            ['start' => '10:00', 'end' => '26:00'],
            ['date' => '2026-13-01'],
            ['operatorId' => 999],
            ['reason' => str_repeat('x', 161)],
        ] as $bad) {
            $body = $bad + ['operatorId' => null, 'date' => self::DAY, 'start' => '10:00', 'end' => '11:00', 'reason' => ''];
            $this->assertNotEmpty($this->json($this->api('POST', '/admin/api/blocks', $body), 422)['errors'], json_encode($bad));
        }
        $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM closures'));
    }

    private function addClosure(string $start, string $end, string $reason = 'Ferie di Natale'): int
    {
        $tz = new \DateTimeZone('Europe/Rome');

        return $this->app()->schedule()->addClosure(new \App\Schedule\Closure(
            null, null, new \DateTimeImmutable($start, $tz), new \DateTimeImmutable($end, $tz), $reason
        ));
    }

    public function test_day_flags_multi_day_closure_with_full_dates(): void
    {
        $this->loginAdmin(Role::Owner);
        $holiday = $this->addClosure('2026-12-24 00:00', '2027-01-07 00:00');
        $fullDay = $this->addClosure('2026-12-23 00:00', '2026-12-24 00:00', 'Inventario');

        $blocks = $this->day('2026-12-29')['blocks'];
        $this->assertSame([[
            'id' => $holiday, 'operatorId' => null, 'start' => '00:00', 'end' => '24:00', 'reason' => 'Ferie di Natale',
            'multiDay' => true, 'from' => '2026-12-24 00:00', 'to' => '2027-01-07 00:00',
        ]], $blocks, 'giorno in mezzo: ritagliato sul giorno ma segnalato su più giorni');

        $first = $this->day('2026-12-24')['blocks'][0];
        $this->assertSame(['00:00', '24:00', true], [$first['start'], $first['end'], $first['multiDay']]);

        $single = $this->day('2026-12-23')['blocks'][0];
        $this->assertSame($fullDay, $single['id']);
        $this->assertFalse($single['multiDay'], 'una giornata intera fino alla mezzanotte non è su più giorni');
    }

    public function test_delete_multi_day_closure_is_refused(): void
    {
        $this->loginAdmin(Role::Owner);
        $holiday = $this->addClosure('2026-12-24 00:00', '2027-01-07 00:00');
        $fullDay = $this->addClosure('2026-12-23 00:00', '2026-12-24 00:00', 'Inventario');

        $r = $this->json($this->api('DELETE', '/admin/api/blocks/' . $holiday), 409);
        $this->assertSame('Chiusura su più giorni: si modifica dalle impostazioni.', $r['error']);
        $this->assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM closures WHERE id = ?', [$holiday]), 'la chiusura resta');

        $this->assertSame(204, $this->api('DELETE', '/admin/api/blocks/' . $fullDay)->status);
        $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM closures WHERE id = ?', [$fullDay]));
    }

    public function test_lunch_break_between_two_shifts_is_returned_for_shading(): void
    {
        $this->loginAdmin(Role::Owner);
        $hours = [];
        foreach ([2, 4, 5, 6] as $d) {
            $hours[] = new WeeklyRange($d, '09:00', '19:00');
        }
        $hours[] = new WeeklyRange(3, '09:00', '13:00');
        $hours[] = new WeeklyRange(3, '14:30', '19:00');
        (new OperatorRepository(self::$db))->saveShifts($this->ids['giulia'], $hours);

        $ops = $this->day()['operators'];
        $this->assertSame([['start' => '13:00', 'end' => '14:30']], $ops[0]['breaks']);
        $this->assertSame([], $ops[1]['breaks'], 'Marco lavora senza pausa');
    }

    public function test_block_of_one_operator_hides_only_their_slots(): void
    {
        $this->loginAdmin(Role::Owner);
        $slots = fn (string $op): array => array_column(
            $this->json($this->request('GET', '/api/slots?services=' . $this->ids['taglio'] . '&operator=' . $op . '&date=' . self::DAY))['slots'],
            'start'
        );
        $this->json($this->api('POST', '/admin/api/blocks', [
            'operatorId' => $this->ids['giulia'], 'date' => self::DAY, 'start' => '10:00', 'end' => '11:00', 'reason' => 'Corso',
        ]), 201);

        $this->assertNotContains('10:00', $slots((string) $this->ids['giulia']));
        $this->assertContains('11:00', $slots((string) $this->ids['giulia']));
        $this->assertContains('10:00', $slots((string) $this->ids['marco']), 'Marco resta prenotabile');
        $this->assertContains('10:00', $slots('any'));
    }

    public function test_range_widens_around_an_appointment_outside_opening_hours(): void
    {
        $this->loginAdmin(Role::Owner);
        $this->insertAppointment(self::DAY . ' 07:40', 30, 'manual');
        $this->insertAppointment(self::DAY . ' 19:10', 50, 'manual', operatorId: $this->ids['marco']);

        $this->assertSame(['start' => '07:30', 'end' => '20:00'], $this->day()['range']);
    }

    public function test_block_until_midnight_is_allowed_with_24_00(): void
    {
        $this->loginAdmin(Role::Owner);
        $block = $this->json($this->api('POST', '/admin/api/blocks', [
            'operatorId' => null, 'date' => self::DAY, 'start' => '18:00', 'end' => '24:00', 'reason' => 'Inventario',
        ]), 201);
        $this->assertSame('24:00', $block['end']);
        $this->assertSame('2026-12-17 00:00', $block['to']);
        $this->assertFalse($block['multiDay']);
        $this->assertSame('2026-12-17 00:00:00', self::$db->value('SELECT end_at FROM closures'));

        foreach (['24:01', '24:30'] as $bad) {
            $this->json($this->api('POST', '/admin/api/blocks', [
                'operatorId' => null, 'date' => self::DAY, 'start' => '18:00', 'end' => $bad, 'reason' => '',
            ]), 422);
        }
        $this->json($this->api('POST', '/admin/api/blocks', [
            'operatorId' => null, 'date' => self::DAY, 'start' => '24:00', 'end' => '24:00', 'reason' => '',
        ]), 422);
    }
}

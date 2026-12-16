<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Booking\BookingRequest;
use App\Customers\Customer;
use App\Customers\CustomerRepository;
use App\Db\Database;
use DateTimeImmutable;
use DateTimeZone;
use Tests\Support\RacingPdo;
use Tests\Support\WebTestCase;

final class BookingFlowTest extends WebTestCase
{
    private const TAKEN = "L'orario scelto non è più disponibile, scegline un altro.";

    /** @var array{taglio:int, colore:int, piega:int, giulia:int, marco:int} */
    private array $ids;
    private CustomerRepository $customers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ids = $this->seedSalon();
        $this->customers = new CustomerRepository(self::$db);
    }

    private function customer(string $name = 'Anna Bianchi', ?string $phone = '+393331234567', string $sub = 'sub-anna'): Customer
    {
        $email = strtolower(strtok($name, ' ')) . '@example.com';

        return $this->customers->findById($this->customers->create(new Customer(null, $name, $email, $phone, $sub, null)));
    }

    /** @return array<string,mixed> */
    private function selection(array $override = []): array
    {
        return $override + [
            'services' => [(string) $this->ids['taglio']],
            'operator' => (string) $this->ids['giulia'],
            'date' => '2026-12-16',
            'time' => '10:00',
            '_csrf' => $this->csrf(),
        ];
    }

    private function pending(array $serviceIds, ?int $operatorId, ?string $start = '2026-12-16 10:00'): void
    {
        $p = ['serviceIds' => $serviceIds, 'operatorId' => $operatorId];
        if ($start !== null) {
            $p['start'] = $start;
        }
        $this->session()->set('pending_booking', $p);
    }

    private function appointmentCount(): int
    {
        return (int) self::$db->value('SELECT COUNT(*) FROM appointments');
    }

    public function test_booking_page_renders_widget_with_brand_variables(): void
    {
        $r = $this->request('GET', '/prenota');
        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('action="/prenota/seleziona"', $r->body);
        $this->assertStringContainsString('name="_csrf" value="' . $this->csrf() . '"', $r->body);
        $this->assertStringContainsString('src="/assets/js/booking.js"', $r->body);
        $this->assertStringContainsString('href="/assets/css/public.css"', $r->body);
        $this->assertStringContainsString(':root{--color-primary:#1f2937', $r->body);
        $this->assertStringContainsString('data-logged-in="0"', $r->body);
        $this->assertStringContainsString('data-today="2026-12-15"', $r->body);
        $this->assertStringContainsString('data-max-days="60"', $r->body);
        $this->assertStringNotContainsString('data-restore', $r->body);
    }

    public function test_booking_page_knows_logged_in_customer(): void
    {
        $this->loginCustomer($this->customer());
        $this->assertStringContainsString('data-logged-in="1"', $this->request('GET', '/prenota')->body);
    }

    public function test_selection_without_login_redirects_to_google(): void
    {
        $r = $this->request('POST', '/prenota/seleziona', $this->selection());
        $this->assertSame(302, $r->status);
        $this->assertSame('/auth/google?return=/prenota/conferma', $r->headers['Location']);
        $this->assertSame(
            ['serviceIds' => [$this->ids['taglio']], 'operatorId' => $this->ids['giulia'], 'start' => '2026-12-16 10:00'],
            $this->session()->get('pending_booking')
        );
    }

    public function test_selection_with_no_preference_stores_null_operator(): void
    {
        $this->request('POST', '/prenota/seleziona', $this->selection([
            'operator' => 'any',
            'services' => [(string) $this->ids['taglio'], (string) $this->ids['piega'], (string) $this->ids['taglio']],
        ]));
        $this->assertSame(
            ['serviceIds' => [$this->ids['taglio'], $this->ids['piega']], 'operatorId' => null, 'start' => '2026-12-16 10:00'],
            $this->session()->get('pending_booking')
        );
    }

    public function test_selection_logged_in_goes_to_confirm_or_phone(): void
    {
        $this->loginCustomer($this->customer());
        $r = $this->request('POST', '/prenota/seleziona', $this->selection());
        $this->assertSame('/prenota/conferma', $r->headers['Location']);

        $this->loginCustomer($this->customer('Bea Neri', null, 'sub-bea'));
        $r = $this->request('POST', '/prenota/seleziona', $this->selection());
        $this->assertSame('/prenota/telefono', $r->headers['Location']);
    }

    public function test_selection_without_csrf_is_rejected(): void
    {
        $r = $this->request('POST', '/prenota/seleziona', $this->selection(['_csrf' => 'sbagliato']));
        $this->assertSame(403, $r->status);
        $this->assertNull($this->session()->get('pending_booking'));

        $sel = $this->selection();
        unset($sel['_csrf']);
        $this->assertSame(403, $this->request('POST', '/prenota/seleziona', $sel)->status);
    }

    /** @return array<string,array{array<string,mixed>}> */
    public static function invalidSelections(): array
    {
        return [
            'nessun servizio' => [['services' => []]],
            'servizi non lista' => [['services' => 'x']],
            'servizio inesistente' => [['services' => ['9999']]],
            'servizio disattivato' => [['services' => ['{piega}']]],
            'operatore non capace' => [['services' => ['{colore}'], 'operator' => '{marco}']],
            'operatore non valido' => [['operator' => 'qualcuno']],
            'data non valida' => [['date' => '2026-13-01']],
            'ora non valida' => [['time' => '25:00']],
            'ora mancante' => [['time' => '']],
        ];
    }

    /** @dataProvider invalidSelections */
    public function test_invalid_selection_returns_to_choice_with_flash(array $override): void
    {
        (new \App\Catalog\ServiceRepository(self::$db))->setActive($this->ids['piega'], false);
        array_walk_recursive($override, function (&$v): void {
            $v = strtr($v, ['{piega}' => (string) $this->ids['piega'], '{colore}' => (string) $this->ids['colore'], '{marco}' => (string) $this->ids['marco']]);
        });
        $r = $this->request('POST', '/prenota/seleziona', $this->selection($override));
        $this->assertSame(302, $r->status);
        $this->assertSame('/prenota', $r->headers['Location']);
        $this->assertNull($this->session()->get('pending_booking'));
        $this->assertStringContainsString('La selezione non è valida, riprova.', $this->request('GET', '/prenota')->body);
    }

    public function test_phone_step_validation_messages(): void
    {
        $this->session()->set('pending_google', ['sub' => 'g-1', 'email' => 'anna@x.it', 'name' => 'Anna']);
        $page = $this->request('GET', '/prenota/telefono');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('name="phone"', $page->body);
        $this->assertStringContainsString('name="privacy"', $page->body);
        $this->assertStringContainsString('href="/privacy"', $page->body);

        $r = $this->request('POST', '/prenota/telefono', ['phone' => 'abc', '_csrf' => $this->csrf()]);
        $this->assertSame(422, $r->status);
        $this->assertStringContainsString('Inserisci un numero di telefono valido.', $r->body);
        $this->assertStringContainsString('Per prenotare devi accettare l&#039;informativa privacy.', $r->body);
        $this->assertStringContainsString('value="abc"', $r->body);

        $r = $this->request('POST', '/prenota/telefono', ['phone' => '333 123 4567', '_csrf' => $this->csrf()]);
        $this->assertSame(422, $r->status);
        $this->assertStringNotContainsString('Inserisci un numero di telefono valido.', $r->body);
        $this->assertStringContainsString('Per prenotare devi accettare l&#039;informativa privacy.', $r->body);

        $r = $this->request('POST', '/prenota/telefono', ['phone' => '', 'privacy' => '1', '_csrf' => $this->csrf()]);
        $this->assertSame(422, $r->status);
        $this->assertStringContainsString('Inserisci un numero di telefono valido.', $r->body);
        $this->assertStringNotContainsString('informativa privacy.</', $r->body);

        $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM customers'));
    }

    public function test_phone_step_registers_customer_logs_in_and_goes_to_confirm(): void
    {
        $this->session()->set('pending_google', ['sub' => 'g-1', 'email' => 'anna@x.it', 'name' => 'Anna']);
        $this->pending([$this->ids['taglio']], null);
        $r = $this->request('POST', '/prenota/telefono', ['phone' => '+39 333-1234567', 'privacy' => '1', '_csrf' => $this->csrf()]);
        $this->assertSame(302, $r->status);
        $this->assertSame('/prenota/conferma', $r->headers['Location']);
        $c = $this->app()->customerAuth()->current();
        $this->assertNotNull($c);
        $this->assertSame('g-1', $c->googleSub);
        $this->assertSame('+393331234567', $c->phone);
        $this->assertSame('anna@x.it', $c->email);
        $this->assertSame('2026-12-15 08:00:00', self::$db->value('SELECT privacy_consent_at FROM customers WHERE id = ?', [$c->id]));
        $this->assertNull($this->session()->get('pending_google'));
    }

    public function test_phone_step_without_pending_booking_goes_to_account(): void
    {
        $this->session()->set('pending_google', ['sub' => 'g-1', 'email' => 'anna@x.it', 'name' => 'Anna']);
        $r = $this->request('POST', '/prenota/telefono', ['phone' => '3331234567', 'privacy' => '1', '_csrf' => $this->csrf()]);
        $this->assertSame('/account', $r->headers['Location']);
    }

    public function test_phone_step_reuses_customer_with_same_google_account(): void
    {
        // Per esempio un'altra scheda ha già completato la registrazione dello stesso account Google.
        $existing = $this->customer('Anna Bianchi', '+393331234567', 'g-1');
        $this->session()->set('pending_google', ['sub' => 'g-1', 'email' => 'anna@x.it', 'name' => 'Anna']);
        $r = $this->request('POST', '/prenota/telefono', ['phone' => '3331234567', 'privacy' => '1', '_csrf' => $this->csrf()]);
        $this->assertSame('/account', $r->headers['Location']);
        $this->assertSame($existing->id, $this->app()->customerAuth()->current()?->id);
        $this->assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM customers'));
    }

    public function test_phone_step_duplicate_key_race_rereads_customer_registered_by_other_tab(): void
    {
        // L'altra scheda inserisce lo stesso account Google tra il controllo e l'INSERT: il nostro INSERT
        // fallisce con 1062 (chiave duplicata su google_sub) e il controller rilegge il cliente vincente.
        $pdo = new RacingPdo(self::dsn(self::databaseName()), self::env('TEST_DB_USER', 'booking'), self::env('TEST_DB_PASS', 'booking'));
        $winner = null;
        $pdo->raceBefore('INSERT INTO `customers`', function () use (&$winner): void {
            $winner = $this->customer('Anna Bianchi', '+393331234567', 'g-1');
        });
        $this->app()->useCustomers(new CustomerRepository(new Database($pdo)));

        $this->session()->set('pending_google', ['sub' => 'g-1', 'email' => 'anna@x.it', 'name' => 'Anna']);
        $r = $this->request('POST', '/prenota/telefono', ['phone' => '3331234567', 'privacy' => '1', '_csrf' => $this->csrf()]);
        $this->assertNotNull($winner, 'la corsa simulata deve essere avvenuta');
        $this->assertSame(302, $r->status);
        $this->assertSame('/account', $r->headers['Location']);
        $this->assertSame($winner->id, $this->app()->customerAuth()->current()?->id);
        $this->assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM customers'));
    }

    public function test_phone_step_rethrows_other_database_errors(): void
    {
        $pdo = new RacingPdo(self::dsn(self::databaseName()), self::env('TEST_DB_USER', 'booking'), self::env('TEST_DB_PASS', 'booking'));
        $pdo->raceBefore('INSERT INTO `customers`', static function (): void {
            $e = new \PDOException('Deadlock simulato');
            $e->errorInfo = ['40001', 1213, 'Deadlock simulato'];
            throw $e;
        });
        $this->app()->useCustomers(new CustomerRepository(new Database($pdo)));
        $this->session()->set('pending_google', ['sub' => 'g-1', 'email' => 'anna@x.it', 'name' => 'Anna']);

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('Deadlock simulato');
        $this->request('POST', '/prenota/telefono', ['phone' => '3331234567', 'privacy' => '1', '_csrf' => $this->csrf()]);
    }

    public function test_change_choice_link_has_touch_size_class(): void
    {
        $this->loginCustomer($this->customer());
        $this->pending([$this->ids['taglio']], $this->ids['giulia']);
        $r = $this->request('GET', '/prenota/conferma');
        $this->assertStringContainsString('<a class="text-link" href="/prenota">Cambia scelta</a>', $r->body);
        $css = (string) file_get_contents(__DIR__ . '/../../../assets/css/public.css');
        $this->assertMatchesRegularExpression('/a\.text-link\s*\{[^}]*display:\s*inline-flex;[^}]*min-height:\s*44px;/', $css);
    }

    public function test_phone_step_without_identity_redirects(): void
    {
        $this->assertSame('/prenota', $this->request('GET', '/prenota/telefono')->headers['Location']);
        $this->assertSame('/prenota', $this->request('POST', '/prenota/telefono', ['phone' => '3331234567', 'privacy' => '1', '_csrf' => $this->csrf()])->headers['Location']);

        $this->loginCustomer($this->customer());
        $this->assertSame('/prenota/conferma', $this->request('GET', '/prenota/telefono')->headers['Location']);
    }

    public function test_phone_step_for_logged_customer_without_phone(): void
    {
        $this->loginCustomer($this->customer('Bea Neri', null, 'sub-bea'));
        $this->assertSame(200, $this->request('GET', '/prenota/telefono')->status);
        $this->pending([$this->ids['taglio']], null);
        $r = $this->request('POST', '/prenota/telefono', ['phone' => '3331234567', 'privacy' => '1', '_csrf' => $this->csrf()]);
        $this->assertSame('/prenota/conferma', $r->headers['Location']);
        $this->assertSame('+393331234567', $this->app()->customerAuth()->current()?->phone);
        $this->assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM customers'));
    }

    public function test_phone_step_without_csrf_is_rejected(): void
    {
        $this->session()->set('pending_google', ['sub' => 'g-1', 'email' => 'anna@x.it', 'name' => 'Anna']);
        $r = $this->request('POST', '/prenota/telefono', ['phone' => '3331234567', 'privacy' => '1']);
        $this->assertSame(403, $r->status);
        $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM customers'));
    }

    public function test_confirm_page_shows_summary(): void
    {
        $this->loginCustomer($this->customer());
        $this->pending([$this->ids['taglio'], $this->ids['piega']], $this->ids['giulia']);
        $r = $this->request('GET', '/prenota/conferma');
        $this->assertSame(200, $r->status);
        foreach (['Taglio donna', 'Piega', '1 h 15 min', 'da 43 €', 'Giulia', 'mercoledì 16 dicembre 2026', '10:00', 'name="_csrf"'] as $text) {
            $this->assertStringContainsString($text, $r->body);
        }

        $this->pending([$this->ids['taglio']], null);
        $r = $this->request('GET', '/prenota/conferma');
        $this->assertStringContainsString('Nessuna preferenza', $r->body);
        $this->assertStringContainsString('45 min', $r->body);
        $this->assertStringContainsString('da 25 €', $r->body);
    }

    public function test_confirm_requires_complete_pending_booking(): void
    {
        $this->loginCustomer($this->customer());
        $this->assertSame('/prenota', $this->request('GET', '/prenota/conferma')->headers['Location']);
        $this->assertSame('/prenota', $this->request('POST', '/prenota/conferma', ['_csrf' => $this->csrf()])->headers['Location']);
        $this->pending([$this->ids['taglio']], null, null);
        $this->assertSame('/prenota', $this->request('GET', '/prenota/conferma')->headers['Location']);
        $this->assertSame('/prenota', $this->request('POST', '/prenota/conferma', ['_csrf' => $this->csrf()])->headers['Location']);
        $this->assertSame(0, $this->appointmentCount());
    }

    public function test_confirm_requires_customer_with_phone(): void
    {
        $this->pending([$this->ids['taglio']], null);
        $this->assertSame('/auth/google?return=/prenota/conferma', $this->request('GET', '/prenota/conferma')->headers['Location']);
        $this->assertSame('/auth/google?return=/prenota/conferma', $this->request('POST', '/prenota/conferma', ['_csrf' => $this->csrf()])->headers['Location']);

        $this->loginCustomer($this->customer('Bea Neri', null, 'sub-bea'));
        $this->assertSame('/prenota/telefono', $this->request('GET', '/prenota/conferma')->headers['Location']);
        $this->assertSame('/prenota/telefono', $this->request('POST', '/prenota/conferma', ['_csrf' => $this->csrf()])->headers['Location']);
        $this->assertSame(0, $this->appointmentCount());
    }

    public function test_confirm_creates_appointment_and_clears_pending(): void
    {
        $anna = $this->customer();
        $this->loginCustomer($anna);
        $this->pending([$this->ids['taglio'], $this->ids['piega']], null);

        $r = $this->request('POST', '/prenota/conferma', ['_csrf' => $this->csrf()]);

        $this->assertSame(302, $r->status);
        $id = (int) self::$db->value('SELECT id FROM appointments');
        $this->assertSame('/prenota/fatto/' . $id, $r->headers['Location']);
        $a = $this->app()->appointments()->findById($id);
        $this->assertSame($anna->id, $a->customerId);
        $this->assertSame('2026-12-16 10:00', $a->start->format('Y-m-d H:i'));
        $this->assertSame('2026-12-16 11:15', $a->end->format('Y-m-d H:i'));
        $this->assertSame('web', $a->source);
        $this->assertNull($this->session()->get('pending_booking'));
        $this->assertSame(['anna@example.com'], array_column($this->mailer()->sent, 'to'));
    }

    public function test_confirm_without_csrf_is_rejected(): void
    {
        $this->loginCustomer($this->customer());
        $this->pending([$this->ids['taglio']], null);
        $this->assertSame(403, $this->request('POST', '/prenota/conferma', ['_csrf' => 'no'])->status);
        $this->assertSame(0, $this->appointmentCount());
        $this->assertNotNull($this->session()->get('pending_booking'));
    }

    public function test_confirm_when_slot_taken_returns_to_choice_with_selection_kept(): void
    {
        $taglio = $this->ids['taglio'];
        $giulia = $this->ids['giulia'];
        $this->loginCustomer($this->customer());
        $this->request('POST', '/prenota/seleziona', $this->selection());
        $this->assertSame(200, $this->request('GET', '/prenota/conferma')->status);

        // tra seleziona e conferma un altro prenota lo stesso slot
        $other = $this->customer('Carla Verdi', '+393400000000', 'sub-carla');
        $this->app()->bookingService()->bookOnline(
            new BookingRequest([$taglio], $giulia, new DateTimeImmutable('2026-12-16 10:00', new DateTimeZone('Europe/Rome'))),
            $other,
            $this->clock()->now()
        );

        $r = $this->request('POST', '/prenota/conferma', ['_csrf' => $this->csrf()]);
        $this->assertSame('/prenota?ripristina=1', $r->headers['Location']);
        $page = $this->request('GET', '/prenota?ripristina=1');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString("L&#039;orario scelto non è più disponibile, scegline un altro.", $page->body);
        $this->assertSame([$taglio], $this->session()->get('pending_booking')['serviceIds']);
        $this->assertSame($giulia, $this->session()->get('pending_booking')['operatorId']);
        $this->assertArrayNotHasKey('start', $this->session()->get('pending_booking'));
        $this->assertStringContainsString(
            'data-restore="' . htmlspecialchars(json_encode(['serviceIds' => [$taglio], 'operatorId' => $giulia]), ENT_QUOTES) . '"',
            $page->body
        );
        $this->assertSame(1, $this->appointmentCount());
    }

    public function test_restore_is_ignored_without_saved_selection(): void
    {
        $page = $this->request('GET', '/prenota?ripristina=1');
        $this->assertSame(200, $page->status);
        $this->assertStringNotContainsString('data-restore', $page->body);
    }

    public function test_done_page_only_for_owner_customer(): void
    {
        $anna = $this->customer();
        $this->loginCustomer($anna);
        $this->pending([$this->ids['taglio']], $this->ids['giulia']);
        $location = $this->request('POST', '/prenota/conferma', ['_csrf' => $this->csrf()])->headers['Location'];
        $id = (int) substr($location, strlen('/prenota/fatto/'));

        $done = $this->request('GET', $location);
        $this->assertSame(200, $done->status);
        foreach (['Prenotazione confermata', 'Taglio donna', 'Giulia', 'mercoledì 16 dicembre 2026', '10:00', 'Aggiungi al calendario',
            'href="/account/appuntamenti/' . $id . '.ics"', '<a class="text-link" href="/account">Le mie prenotazioni</a>'] as $text) {
            $this->assertStringContainsString($text, $done->body);
        }

        $this->loginCustomer($this->customer('Bea Neri', '+393335555555', 'sub-bea'));
        $this->assertSame(404, $this->request('GET', $location)->status);
        $this->assertSame(404, $this->request('GET', '/prenota/fatto/99999')->status);
        $this->assertSame(404, $this->request('GET', '/prenota/fatto/abc')->status);

        $this->app()->customerAuth()->logout();
        $r = $this->request('GET', $location);
        $this->assertSame(302, $r->status);
        $this->assertSame('/auth/google?return=/prenota/fatto/' . $id, $r->headers['Location']);
    }

    public function test_google_callback_with_new_identity_logs_out_current_customer(): void
    {
        $this->loginCustomer($this->customer());
        $this->request('GET', '/auth/google', ['return' => '/prenota/conferma']);
        $state = (string) $this->session()->get('google_state');
        $r = $this->request('GET', '/auth/google/callback', ['fake' => '1', 'state' => $state, 'email' => 'nuova@x.it', 'name' => 'Nuova']);
        $this->assertSame('/prenota/telefono', $r->headers['Location']);
        $this->assertSame('nuova@x.it', $this->session()->get('pending_google')['email']);
        $this->assertNull($this->session()->get('customer_id'));
        $this->assertNull($this->app()->customerAuth()->current());
    }

    public function test_full_flow_for_new_customer(): void
    {
        $r = $this->request('POST', '/prenota/seleziona', $this->selection(['operator' => 'any']));
        $this->assertSame('/auth/google?return=/prenota/conferma', $r->headers['Location']);
        $this->request('GET', '/auth/google', ['return' => '/prenota/conferma']);
        $state = (string) $this->session()->get('google_state');
        $r = $this->request('GET', '/auth/google/callback', ['fake' => '1', 'state' => $state, 'email' => 'dora@x.it', 'name' => 'Dora']);
        $this->assertSame('/prenota/telefono', $r->headers['Location']);
        $r = $this->request('POST', '/prenota/telefono', ['phone' => '0039 3331234567', 'privacy' => '1', '_csrf' => $this->csrf()]);
        $this->assertSame('/prenota/conferma', $r->headers['Location']);
        $this->assertStringContainsString('Nessuna preferenza', $this->request('GET', '/prenota/conferma')->body);
        $r = $this->request('POST', '/prenota/conferma', ['_csrf' => $this->csrf()]);
        $this->assertStringStartsWith('/prenota/fatto/', $r->headers['Location']);
        $this->assertStringContainsString('Prenotazione confermata', $this->request('GET', $r->headers['Location'])->body);
        $this->assertSame('Dora', self::$db->value('SELECT customer_name FROM appointments'));
    }
}

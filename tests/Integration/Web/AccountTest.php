<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Customers\Customer;
use App\Customers\CustomerRepository;
use Tests\Support\WebTestCase;

final class AccountTest extends WebTestCase
{
    /** @var array{taglio:int, colore:int, piega:int, giulia:int, marco:int} */
    private array $ids;
    private CustomerRepository $customers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ids = $this->seedSalon();
        $this->customers = new CustomerRepository(self::$db);
    }

    private function customer(string $name = 'Anna Bianchi', string $sub = 'sub-anna'): Customer
    {
        $email = strtolower(strtok($name, ' ')) . '@example.com';

        return $this->customers->findById($this->customers->create(new Customer(null, $name, $email, '+393331234567', $sub, null)));
    }

    private function appointment(Customer $c, string $start, string $source = 'web', string $status = 'confirmed', string $service = 'Taglio donna'): int
    {
        $startAt = new \DateTimeImmutable($start);

        return $this->app()->appointments()->insert([
            'operator_id' => $this->ids['giulia'],
            'customer_id' => $c->id,
            'customer_name' => $c->name,
            'customer_phone' => $c->phone,
            'customer_email' => $c->email,
            'start_at' => $startAt->format('Y-m-d H:i:s'),
            'end_at' => $startAt->modify('+45 minutes')->format('Y-m-d H:i:s'),
            'source' => $source,
            'status' => $status,
            'send_emails' => 1,
            'created_at' => '2026-12-01 10:00:00',
        ], [['service_id' => $this->ids['taglio'], 'name' => $service, 'duration_min' => 45, 'price_from_cents' => 2500]]);
    }

    private function statusOf(int $id): string
    {
        return (string) self::$db->value('SELECT status FROM appointments WHERE id = ?', [$id]);
    }

    public function test_account_requires_login(): void
    {
        $r = $this->request('GET', '/account');
        $this->assertSame(302, $r->status);
        $this->assertSame('/auth/google?return=/account', $r->headers['Location']);

        $this->assertSame(302, $this->request('GET', '/account/appuntamenti/1.ics')->status);
        $this->assertSame(302, $this->request('POST', '/account/appuntamenti/1/disdici', ['_csrf' => $this->csrf()])->status);
        $this->assertSame(302, $this->request('POST', '/account/richiesta-cancellazione', ['_csrf' => $this->csrf(), 'conferma' => '1'])->status);
    }

    public function test_lists_only_own_future_appointments(): void
    {
        $anna = $this->customer();
        $bea = $this->customer('Bea Neri', 'sub-bea');
        $this->appointment($anna, '2026-12-17 10:00', service: 'Colore mio');
        $this->appointment($anna, '2026-12-10 10:00', service: 'Servizio passato');
        $this->appointment($anna, '2026-12-18 10:00', status: 'cancelled', service: 'Servizio annullato');
        $this->appointment($bea, '2026-12-17 15:00', service: 'Servizio di Bea');
        $this->loginCustomer($anna);

        $r = $this->request('GET', '/account');

        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('Colore mio', $r->body);
        $this->assertStringContainsString('17 dicembre', $r->body);
        $this->assertStringContainsString('10:00', $r->body);
        $this->assertStringContainsString('Aggiungi al calendario', $r->body);
        foreach (['Servizio passato', 'Servizio annullato', 'Servizio di Bea'] as $other) {
            $this->assertStringNotContainsString($other, $r->body);
        }
        $this->assertStringContainsString('Chiedi la cancellazione dei tuoi dati', $r->body);
        $this->assertStringContainsString('Esci', $r->body);
    }

    public function test_manual_appointments_are_not_exposed_or_actionable(): void
    {
        $anna = $this->customer();
        $this->appointment($anna, '2026-12-17 10:00', service: 'Servizio web');
        $manual = $this->appointment($anna, '2026-12-18 10:00', 'manual', service: 'Servizio da telefono');
        $this->loginCustomer($anna);

        $body = $this->request('GET', '/account')->body;
        $this->assertStringContainsString('Servizio web', $body);
        $this->assertStringNotContainsString('Servizio da telefono', $body);

        $this->assertSame(404, $this->request('GET', '/account/appuntamenti/' . $manual . '.ics')->status);
        $this->assertSame(404, $this->request('POST', '/account/appuntamenti/' . $manual . '/disdici', ['_csrf' => $this->csrf()])->status);
        $this->assertSame('confirmed', $this->statusOf($manual));
    }

    public function test_cancel_button_hidden_inside_deadline(): void
    {
        $this->app()->settings()->set('salon_phone', '+39 055 123456');
        $anna = $this->customer();
        $this->appointment($anna, '2026-12-16 07:00'); // tra 23 ore
        $this->loginCustomer($anna);

        $body = $this->request('GET', '/account')->body;

        $this->assertStringContainsString('Per disdire chiama il', $body);
        $this->assertStringContainsString('href="tel:+39055123456"', $body);
        $this->assertStringNotContainsString('Disdici', $body);
    }

    public function test_cancel_button_shown_outside_deadline(): void
    {
        $anna = $this->customer();
        $this->appointment($anna, '2026-12-17 10:00');
        $this->loginCustomer($anna);

        $body = $this->request('GET', '/account')->body;

        $this->assertStringContainsString('Disdici', $body);
        $this->assertStringNotContainsString('Per disdire chiama il', $body);
        // Disdici ed Esci con lo stile dei pulsanti dell'area pubblica (button.secondary, area di tocco 44px).
        $this->assertStringContainsString('<button type="submit" class="secondary">Disdici</button>', $body);
        $this->assertStringContainsString('<button type="submit" class="secondary">Esci</button>', $body);
    }

    public function test_cancel_outside_deadline_cancels_and_flashes(): void
    {
        $this->app()->settings()->set('salon_email', 'salone@example.com');
        $anna = $this->customer();
        $id = $this->appointment($anna, '2026-12-17 10:00');
        $this->loginCustomer($anna);

        $r = $this->request('POST', '/account/appuntamenti/' . $id . '/disdici', ['_csrf' => $this->csrf()]);

        $this->assertSame(302, $r->status);
        $this->assertSame('cancelled', $this->statusOf($id));
        $this->assertContains('salone@example.com', array_column($this->mailer()->sent, 'to'));
        $page = $this->request('GET', $r->headers['Location']);
        $this->assertStringContainsString('Prenotazione disdetta.', $page->body);
        $this->assertStringNotContainsString('Prenotazione disdetta.', $this->request('GET', '/account')->body);
    }

    public function test_cancel_inside_deadline_is_rejected(): void
    {
        $anna = $this->customer();
        $id = $this->appointment($anna, '2026-12-16 07:00');
        $this->loginCustomer($anna);

        $r = $this->request('POST', '/account/appuntamenti/' . $id . '/disdici', ['_csrf' => $this->csrf()]);

        $this->assertSame(302, $r->status);
        $this->assertSame('confirmed', $this->statusOf($id));
        $this->assertStringContainsString(
            'Mancano meno di 24 ore: per disdire chiama il salone.',
            $this->request('GET', $r->headers['Location'])->body
        );
    }

    public function test_cancel_of_someone_elses_or_missing_appointment_is_404(): void
    {
        $anna = $this->customer();
        $bea = $this->customer('Bea Neri', 'sub-bea');
        $id = $this->appointment($bea, '2026-12-17 10:00');
        $this->loginCustomer($anna);

        $this->assertSame(404, $this->request('POST', '/account/appuntamenti/' . $id . '/disdici', ['_csrf' => $this->csrf()])->status);
        $this->assertSame(404, $this->request('POST', '/account/appuntamenti/99999/disdici', ['_csrf' => $this->csrf()])->status);
        $this->assertSame('confirmed', $this->statusOf($id));
    }

    public function test_cancel_and_deletion_request_require_csrf(): void
    {
        $anna = $this->customer();
        $id = $this->appointment($anna, '2026-12-17 10:00');
        $this->loginCustomer($anna);

        $this->assertSame(403, $this->request('POST', '/account/appuntamenti/' . $id . '/disdici', ['_csrf' => 'sbagliato'])->status);
        $this->assertSame(403, $this->request('POST', '/account/richiesta-cancellazione', [])->status);
        $this->assertSame('confirmed', $this->statusOf($id));
        $this->assertSame([], $this->mailer()->sent);
    }

    public function test_ics_download_headers_and_ownership(): void
    {
        $anna = $this->customer();
        $bea = $this->customer('Bea Neri', 'sub-bea');
        $mine = $this->appointment($anna, '2026-12-17 10:00');
        $theirs = $this->appointment($bea, '2026-12-17 15:00');
        $this->loginCustomer($anna);

        $r = $this->request('GET', '/account/appuntamenti/' . $mine . '.ics');

        $this->assertSame(200, $r->status);
        $this->assertSame('text/calendar; charset=utf-8; method=PUBLISH', $r->headers['Content-Type']);
        $this->assertSame('attachment; filename="appuntamento.ics"', $r->headers['Content-Disposition']);
        $this->assertStringContainsString('BEGIN:VCALENDAR', $r->body);
        $this->assertStringContainsString('DTSTART:20261217T090000Z', $r->body);
        $this->assertSame(404, $this->request('GET', '/account/appuntamenti/' . $theirs . '.ics')->status);
        $this->assertSame(404, $this->request('GET', '/account/appuntamenti/99999.ics')->status);
    }

    public function test_deletion_request_emails_salon(): void
    {
        $this->app()->settings()->set('salon_email', 'salone@example.com');
        $anna = $this->customer('Anna <b>Bianchi</b>');
        $this->loginCustomer($anna);

        $r = $this->request('POST', '/account/richiesta-cancellazione', ['_csrf' => $this->csrf(), 'conferma' => '1']);

        $this->assertSame(302, $r->status);
        $this->assertCount(1, $this->mailer()->sent);
        $mail = $this->mailer()->sent[0];
        $this->assertSame('salone@example.com', $mail['to']);
        $this->assertSame('Richiesta cancellazione dati: Anna <b>Bianchi</b>', $mail['subject']);
        $this->assertStringContainsString('+393331234567', $mail['html']);
        $this->assertStringContainsString('anna@example.com', $mail['html']);
        $this->assertStringContainsString('Anna &lt;b&gt;Bianchi&lt;/b&gt;', $mail['html']);
        $this->assertStringNotContainsString('<b>Bianchi', $mail['html']);
        $this->assertStringContainsString('Richiesta inviata al salone. Ti contatterà per conferma.', $this->request('GET', $r->headers['Location'])->body);
    }

    public function test_deletion_request_falls_back_to_owner_email(): void
    {
        $this->loginAdmin(\App\Security\Role::Owner);
        $this->app()->adminAuth()->logout();
        $this->loginCustomer($this->customer());

        $this->request('POST', '/account/richiesta-cancellazione', ['_csrf' => $this->csrf(), 'conferma' => '1']);

        $this->assertSame(['owner@salone.test'], array_column($this->mailer()->sent, 'to'));
    }

    public function test_deletion_request_without_recipient_reports_error(): void
    {
        $this->loginCustomer($this->customer());

        $r = $this->request('POST', '/account/richiesta-cancellazione', ['_csrf' => $this->csrf(), 'conferma' => '1']);

        $this->assertSame([], $this->mailer()->sent);
        $this->assertStringContainsString(
            'Non è stato possibile inviare la richiesta, chiama il salone.',
            $this->request('GET', $r->headers['Location'])->body
        );
    }

    public function test_deletion_request_mail_failure_reports_error(): void
    {
        $this->app()->settings()->set('salon_email', 'salone@example.com');
        $this->mailer()->failWith(new \RuntimeException('SMTP giù'));
        $this->loginCustomer($this->customer());

        $r = $this->request('POST', '/account/richiesta-cancellazione', ['_csrf' => $this->csrf(), 'conferma' => '1']);

        $page = $this->request('GET', $r->headers['Location'])->body;
        $this->assertStringContainsString('Non è stato possibile inviare la richiesta, chiama il salone.', $page);
        $this->assertStringNotContainsString('SMTP', $page);
    }

    public function test_outcome_is_a_one_time_flash_not_a_query_parameter(): void
    {
        $anna = $this->customer();
        $id = $this->appointment($anna, '2026-12-17 10:00');
        $this->loginCustomer($anna);

        $r = $this->request('POST', '/account/appuntamenti/' . $id . '/disdici', ['_csrf' => $this->csrf()]);

        $this->assertSame('/account', $r->headers['Location']);
        $this->assertStringContainsString('Prenotazione disdetta.', $this->request('GET', '/account')->body);
        $this->assertStringNotContainsString('Prenotazione disdetta.', $this->request('GET', '/account')->body);
        // Un link con ?esito= non fa più comparire messaggi.
        $this->assertStringNotContainsString('Prenotazione disdetta.', $this->request('GET', '/account?esito=disdetta')->body);
    }

    public function test_appointment_exactly_at_deadline_can_be_cancelled(): void
    {
        $anna = $this->customer();
        $id = $this->appointment($anna, '2026-12-16 08:00'); // esattamente 24 ore dopo le 08:00 del 15/12
        $this->loginCustomer($anna);

        $this->assertStringContainsString('/disdici', $this->request('GET', '/account')->body);
        $r = $this->request('POST', '/account/appuntamenti/' . $id . '/disdici', ['_csrf' => $this->csrf()]);

        $this->assertSame('cancelled', $this->statusOf($id));
        $this->assertStringContainsString('Prenotazione disdetta.', $this->request('GET', $r->headers['Location'])->body);
    }

    public function test_one_minute_inside_deadline_cannot_be_cancelled(): void
    {
        $anna = $this->customer();
        $id = $this->appointment($anna, '2026-12-16 07:59');
        $this->loginCustomer($anna);

        $this->assertStringNotContainsString('/disdici', $this->request('GET', '/account')->body);
        $this->request('POST', '/account/appuntamenti/' . $id . '/disdici', ['_csrf' => $this->csrf()]);
        $this->assertSame('confirmed', $this->statusOf($id));
    }

    public function test_deletion_request_needs_confirmation_page(): void
    {
        $this->app()->settings()->set('salon_email', 'salone@example.com');
        $this->assertSame('/auth/google?return=/account', $this->request('GET', '/account/richiesta-cancellazione')->headers['Location']);
        $this->loginCustomer($this->customer());

        $account = $this->request('GET', '/account')->body;
        $this->assertStringContainsString('href="/account/richiesta-cancellazione"', $account);
        $this->assertStringNotContainsString('action="/account/richiesta-cancellazione"', $account);

        $page = $this->request('GET', '/account/richiesta-cancellazione');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('Confermi la richiesta?', $page->body);
        $this->assertStringContainsString('action="/account/richiesta-cancellazione"', $page->body);
        $this->assertStringContainsString('name="conferma" value="1"', $page->body);
        $this->assertStringContainsString('name="_csrf" value="' . $this->csrf() . '"', $page->body);
        $this->assertStringContainsString('href="/account"', $page->body);

        // Senza la conferma il POST rimanda alla pagina di conferma e non invia nulla.
        $r = $this->request('POST', '/account/richiesta-cancellazione', ['_csrf' => $this->csrf()]);
        $this->assertSame('/account/richiesta-cancellazione', $r->headers['Location']);
        $this->assertSame([], $this->mailer()->sent);
    }

    public function test_deletion_request_is_limited_to_one_every_24_hours(): void
    {
        $this->app()->settings()->set('salon_email', 'salone@example.com');
        $anna = $this->customer();
        $this->loginCustomer($anna);
        $confirm = ['_csrf' => $this->csrf(), 'conferma' => '1'];

        $this->request('POST', '/account/richiesta-cancellazione', $confirm);
        $this->assertCount(1, $this->mailer()->sent);

        $this->clock()->set('2026-12-16 07:59');
        $r = $this->request('POST', '/account/richiesta-cancellazione', $confirm);
        $this->assertCount(1, $this->mailer()->sent);
        $this->assertSame('/account', $r->headers['Location']);
        $this->assertStringContainsString('Hai già inviato la richiesta nelle ultime 24 ore', $this->request('GET', '/account')->body);
        $page = $this->request('GET', '/account/richiesta-cancellazione')->body;
        $this->assertStringContainsString('Hai già inviato la richiesta nelle ultime 24 ore', $page);
        $this->assertStringNotContainsString('name="conferma"', $page);

        // Un'altra cliente non è bloccata dalla richiesta di Anna.
        $this->loginCustomer($this->customer('Bea Neri', 'sub-bea'));
        $this->request('POST', '/account/richiesta-cancellazione', ['_csrf' => $this->csrf(), 'conferma' => '1']);
        $this->assertCount(2, $this->mailer()->sent);

        $this->loginCustomer($anna);
        $this->clock()->set('2026-12-16 08:00'); // 24 ore esatte dopo la prima
        $this->request('POST', '/account/richiesta-cancellazione', ['_csrf' => $this->csrf(), 'conferma' => '1']);
        $this->assertCount(3, $this->mailer()->sent);
    }

    public function test_failed_deletion_request_can_be_retried_at_once(): void
    {
        $this->app()->settings()->set('salon_email', 'salone@example.com');
        $this->mailer()->failWith(new \RuntimeException('SMTP giù'));
        $this->loginCustomer($this->customer());
        $this->request('POST', '/account/richiesta-cancellazione', ['_csrf' => $this->csrf(), 'conferma' => '1']);

        $this->mailer()->failWith(null);
        $this->request('POST', '/account/richiesta-cancellazione', ['_csrf' => $this->csrf(), 'conferma' => '1']);
        $this->assertCount(1, $this->mailer()->sent);
    }

    public function test_deletion_request_subject_has_no_line_breaks_from_name(): void
    {
        $this->app()->settings()->set('salon_email', 'salone@example.com');
        $this->loginCustomer($this->customer("Anna\r\nBcc: spia@example.com\tX"));

        $this->request('POST', '/account/richiesta-cancellazione', ['_csrf' => $this->csrf(), 'conferma' => '1']);

        $this->assertSame('Richiesta cancellazione dati: Anna Bcc: spia@example.com X', $this->mailer()->sent[0]['subject']);
    }

    public function test_privacy_page_shows_salon_legal_data(): void
    {
        $s = $this->app()->settings();
        $s->set('legal_name', 'Giulia Rossi Acconciature S.n.c.');
        $s->set('vat_number', 'IT01234567890');
        $s->set('salon_address', 'Via Roma 1, Firenze');
        $s->set('salon_email', 'salone@example.com');

        $r = $this->request('GET', '/privacy');

        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('<!-- Modello da far verificare a un consulente privacy -->', $r->body);
        foreach (['Giulia Rossi Acconciature S.n.c.', 'IT01234567890', 'Via Roma 1, Firenze', 'salone@example.com', 'Google'] as $text) {
            $this->assertStringContainsString($text, $r->body);
        }
    }
}

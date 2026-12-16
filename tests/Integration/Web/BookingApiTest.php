<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Booking\BookingRequest;
use App\Catalog\Operator;
use App\Catalog\OperatorRepository;
use App\Catalog\ServiceRepository;
use App\Customers\Customer;
use App\Customers\CustomerRepository;
use App\Http\Response;
use DateTimeImmutable;
use DateTimeZone;
use Tests\Support\WebTestCase;

final class BookingApiTest extends WebTestCase
{
    /** @var array{taglio:int, colore:int, piega:int, giulia:int, marco:int} */
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ids = $this->seedSalon();
    }

    /** @return array<string,mixed> */
    private function json(Response $r, int $status = 200): array
    {
        $this->assertSame($status, $r->status, $r->body);
        $this->assertStringStartsWith('application/json', $r->headers['Content-Type']);

        return json_decode($r->body, true, 512, JSON_THROW_ON_ERROR);
    }

    private function bookFor(int $operatorId, string $start, int $serviceId): void
    {
        $customers = new CustomerRepository(self::$db);
        $c = $customers->findById($customers->create(new Customer(null, 'Altra', 'altra@x.it', '+393339999999', 'sub-altra-' . $start, null)));
        $this->app()->bookingService()->bookOnline(
            new BookingRequest([$serviceId], $operatorId, new DateTimeImmutable($start, new DateTimeZone('Europe/Rome'))),
            $c,
            $this->clock()->now()
        );
    }

    /** @return list<string> */
    private function starts(string $query): array
    {
        return array_map(static fn (array $s) => $s['start'], $this->json($this->request('GET', '/api/slots?' . $query))['slots']);
    }

    public function test_catalog_lists_active_only(): void
    {
        ['taglio' => $taglio, 'colore' => $colore, 'piega' => $piega, 'giulia' => $giulia, 'marco' => $marco] = $this->ids;
        (new ServiceRepository(self::$db))->setActive($piega, false);
        (new OperatorRepository(self::$db))->save(new Operator(null, 'Sara', 'sara.jpg', false, 3, [$taglio]));
        (new OperatorRepository(self::$db))->save(new Operator($marco, 'Marco', 'marco foto.jpg', true, 2, [$taglio]));

        $data = $this->json($this->request('GET', '/api/catalog'));

        $this->assertSame([
            ['id' => $taglio, 'category' => 'Donna', 'name' => 'Taglio donna', 'durationMinutes' => 45, 'priceFrom' => 25, 'priceFromCents' => 2500],
            ['id' => $colore, 'category' => 'Donna', 'name' => 'Colore', 'durationMinutes' => 90, 'priceFrom' => 50, 'priceFromCents' => 5000],
        ], $data['services']);
        $this->assertSame([
            ['id' => $giulia, 'name' => 'Giulia', 'photo' => null, 'serviceIds' => [$taglio, $colore]],
            ['id' => $marco, 'name' => 'Marco', 'photo' => '/media/marco%20foto.jpg', 'serviceIds' => [$taglio]],
        ], $data['operators']);
    }

    public function test_catalog_price_null_when_missing(): void
    {
        self::$db->update('services', ['price_from_cents' => null], ['id' => $this->ids['taglio']]);
        $data = $this->json($this->request('GET', '/api/catalog'));
        $this->assertNull($data['services'][0]['priceFrom']);
        $this->assertNull($data['services'][0]['priceFromCents']);
    }

    public function test_catalog_keeps_cents_for_the_widget_total(): void
    {
        self::$db->update('services', ['price_from_cents' => 2350], ['id' => $this->ids['taglio']]);
        $data = $this->json($this->request('GET', '/api/catalog'));
        $this->assertSame(2350, $data['services'][0]['priceFromCents']);
        $this->assertSame(24, $data['services'][0]['priceFrom']);
    }

    public function test_slots_for_specific_operator(): void
    {
        $taglio = $this->ids['taglio'];
        $giulia = $this->ids['giulia'];
        $r = $this->request('GET', "/api/slots?services=$taglio&operator=$giulia&date=2026-12-16");
        $data = $this->json($r);
        $this->assertSame('09:00', $data['slots'][0]['start']);
        $this->assertSame(['start' => '09:00', 'end' => '09:45'], $data['slots'][0]);
        $this->assertSame('18:15', end($data['slots'])['start']);
    }

    public function test_slots_sum_durations_of_all_services(): void
    {
        ['taglio' => $taglio, 'piega' => $piega, 'giulia' => $giulia] = $this->ids;
        $data = $this->json($this->request('GET', "/api/slots?services=$taglio,$piega&operator=$giulia&date=2026-12-16"));
        $this->assertSame(['start' => '09:00', 'end' => '10:15'], $data['slots'][0]);
    }

    public function test_slots_any_operator_merges(): void
    {
        ['taglio' => $taglio, 'giulia' => $giulia, 'marco' => $marco] = $this->ids;
        $this->bookFor($giulia, '2026-12-16 09:00', $taglio);
        $this->bookFor($marco, '2026-12-16 10:00', $taglio);

        $this->assertSame('09:45', $this->starts("services=$taglio&operator=$giulia&date=2026-12-16")[0]);
        $marcoStarts = $this->starts("services=$taglio&operator=$marco&date=2026-12-16");
        $this->assertSame('09:00', $marcoStarts[0]);
        $this->assertNotContains('10:00', $marcoStarts);

        $any = $this->json($this->request('GET', "/api/slots?services=$taglio&operator=any&date=2026-12-16"))['slots'];
        $starts = array_map(static fn (array $s) => $s['start'], $any);
        $this->assertSame('09:00', $starts[0]);
        $this->assertContains('10:00', $starts); // Giulia è libera alle 10
        $this->assertSame(array_values(array_unique($starts)), $starts);
        $sorted = $starts;
        sort($sorted);
        $this->assertSame($sorted, $starts);
        $this->assertSame(['start', 'end'], array_keys($any[0])); // nessun id di operatore esposto
    }

    public function test_slots_respect_min_notice_today(): void
    {
        ['taglio' => $taglio] = $this->ids;
        // Ora fissa 08:00 del 15/12 + 120 minuti di anticipo minimo.
        $this->assertSame('10:00', $this->starts("services=$taglio&operator=any&date=2026-12-15")[0]);
    }

    public function test_days_marks_closed_weekday_unavailable(): void
    {
        $taglio = $this->ids['taglio'];
        $data = $this->json($this->request('GET', "/api/days?services=$taglio&operator=any&from=2026-12-15&days=14"));
        $this->assertCount(14, $data['days']);
        $byDate = array_column($data['days'], 'available', 'date');
        $this->assertSame('2026-12-15', $data['days'][0]['date']);
        $this->assertSame('2026-12-28', $data['days'][13]['date']);
        $this->assertTrue($byDate['2026-12-16']);
        $this->assertFalse($byDate['2026-12-20']); // domenica
        $this->assertFalse($byDate['2026-12-21']); // lunedì
        $this->assertTrue($byDate['2026-12-22']);
    }

    public function test_days_are_capped_at_31_and_beyond_window_unavailable(): void
    {
        $taglio = $this->ids['taglio'];
        $data = $this->json($this->request('GET', "/api/days?services=$taglio&operator=any&from=2027-02-10&days=99"));
        $this->assertCount(31, $data['days']);
        $byDate = array_column($data['days'], 'available', 'date');
        $this->assertTrue($byDate['2027-02-12']);  // venerdì entro i 60 giorni
        $this->assertFalse($byDate['2027-02-16']); // martedì oltre la finestra
    }

    public function test_days_in_the_past_are_unavailable(): void
    {
        $taglio = $this->ids['taglio'];
        $data = $this->json($this->request('GET', "/api/days?services=$taglio&operator=any&from=2026-12-08&days=7"));
        $this->assertSame([false], array_values(array_unique(array_column($data['days'], 'available'))));
    }

    /** @return array<string,array{string}> */
    public static function invalidQueries(): array
    {
        return [
            'servizi mancanti' => ['/api/slots?operator=any&date=2026-12-16'],
            'servizi vuoti' => ['/api/slots?services=&operator=any&date=2026-12-16'],
            'servizio inesistente' => ['/api/slots?services=9999&operator=any&date=2026-12-16'],
            'servizio non numerico' => ['/api/slots?services=abc&operator=any&date=2026-12-16'],
            'operatore mancante' => ['/api/slots?services={taglio}&date=2026-12-16'],
            'operatore non capace' => ['/api/slots?services={colore}&operator={marco}&date=2026-12-16'],
            'operatore inesistente' => ['/api/slots?services={taglio}&operator=9999&date=2026-12-16'],
            'data mancante' => ['/api/slots?services={taglio}&operator=any'],
            'data non valida' => ['/api/slots?services={taglio}&operator=any&date=2026-02-30'],
            'giorni senza from' => ['/api/days?services={taglio}&operator=any'],
            'giorni con from errato' => ['/api/days?services={taglio}&operator=any&from=domani'],
            'giorni servizio disattivato' => ['/api/days?services={piega}&operator=any&from=2026-12-16'],
            'giorni zero' => ['/api/days?services={taglio}&operator=any&from=2026-12-16&days=0'],
            'giorni non numerici' => ['/api/days?services={taglio}&operator=any&from=2026-12-16&days=abc'],
            'giorni negativi' => ['/api/days?services={taglio}&operator=any&from=2026-12-16&days=-3'],
            'giorni array' => ['/api/days?services={taglio}&operator=any&from=2026-12-16&days[]=3'],
        ];
    }

    /** @dataProvider invalidQueries */
    public function test_invalid_services_return_422(string $url): void
    {
        (new ServiceRepository(self::$db))->setActive($this->ids['piega'], false);
        $url = strtr($url, [
            '{taglio}' => (string) $this->ids['taglio'],
            '{colore}' => (string) $this->ids['colore'],
            '{piega}' => (string) $this->ids['piega'],
            '{marco}' => (string) $this->ids['marco'],
        ]);
        $data = $this->json($this->request('GET', $url), 422);
        $this->assertIsString($data['error']);
        $this->assertNotSame('', $data['error']);
    }

    public function test_inactive_operator_is_rejected(): void
    {
        ['taglio' => $taglio, 'marco' => $marco] = $this->ids;
        (new OperatorRepository(self::$db))->setActive($marco, false);
        $this->json($this->request('GET', "/api/slots?services=$taglio&operator=$marco&date=2026-12-16"), 422);
    }

    public function test_days_for_service_without_capable_operator_are_all_unavailable(): void
    {
        // Servizio attivo ma nessun operatore attivo lo sa fare: nessuna query di disponibilità, tutti i giorni chiusi.
        $barba = (new ServiceRepository(self::$db))->save(new \App\Catalog\Service(null, 'Uomo', 'Barba', 20, 1000, true, 4));
        $data = $this->json($this->request('GET', "/api/days?services=$barba&operator=any&from=2026-12-16&days=7"));
        $this->assertCount(7, $data['days']);
        $this->assertSame('2026-12-16', $data['days'][0]['date']);
        $this->assertSame([false], array_values(array_unique(array_column($data['days'], 'available'))));
        $this->assertSame([], $this->json($this->request('GET', "/api/slots?services=$barba&operator=any&date=2026-12-16"))['slots']);
    }
}

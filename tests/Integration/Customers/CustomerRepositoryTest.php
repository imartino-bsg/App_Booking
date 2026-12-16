<?php

declare(strict_types=1);

namespace Tests\Integration\Customers;

use App\Auth\GoogleIdentity;
use App\Customers\Customer;
use App\Customers\CustomerRepository;
use DateTimeImmutable;
use Tests\Support\DbTestCase;

final class CustomerRepositoryTest extends DbTestCase
{
    private CustomerRepository $repo;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = new CustomerRepository(self::$db);
        $this->now = new DateTimeImmutable('2027-01-10 09:30:00');
    }

    public function test_create_and_find(): void
    {
        $id = $this->repo->create(new Customer(null, 'Maria', 'm@example.com', '+393331234567', null, null));
        $c = $this->repo->findById($id);
        $this->assertSame('Maria', $c->name);
        $this->assertSame($id, $this->repo->findByPhone('+393331234567')->id);
        $this->assertNull($this->repo->findByPhone('+390000000000'));
        $this->assertNull($this->repo->findById($id + 100));
    }

    public function test_google_registration_merges_with_manual_customer_by_phone(): void
    {
        $id = $this->repo->create(new Customer(null, 'Sig.ra Rossi', null, '+393331234567', null, null));
        $c = $this->repo->registerGoogleCustomer(new GoogleIdentity('g-1', 'anna@example.com', 'Anna Rossi', true), '+393331234567', $this->now);
        $this->assertSame($id, $c->id);
        $this->assertSame('g-1', $c->googleSub);
        $this->assertSame('anna@example.com', $c->email);
        $this->assertSame('2027-01-10 09:30:00', $c->privacyConsentAt->format('Y-m-d H:i:s'));
        $this->assertSame($id, $this->repo->findByGoogleSub('g-1')->id);
    }

    public function test_phone_linked_to_other_google_account_creates_new_customer(): void
    {
        $first = $this->repo->registerGoogleCustomer(new GoogleIdentity('g-1', 'mamma@example.com', 'Mamma', true), '+393331234567', $this->now);
        $second = $this->repo->registerGoogleCustomer(new GoogleIdentity('g-2', 'figlia@example.com', 'Figlia', true), '+393331234567', $this->now);
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('g-2', $second->googleSub);
        $this->assertSame('g-1', $this->repo->findById($first->id)->googleSub);
    }

    public function test_phone_absent_creates_new_customer(): void
    {
        $c = $this->repo->registerGoogleCustomer(new GoogleIdentity('g-1', 'a@example.com', 'Anna', true), '+393331234567', $this->now);
        $this->assertNotNull($c->id);
        $this->assertSame('Anna', $c->name);
        $this->assertSame('+393331234567', $c->phone);
    }

    public function test_returning_google_customer_is_updated_not_duplicated(): void
    {
        $first = $this->repo->registerGoogleCustomer(new GoogleIdentity('g-1', 'a@example.com', 'Anna', true), '+393331234567', $this->now);
        $later = new DateTimeImmutable('2027-02-01 10:00:00');
        $again = $this->repo->registerGoogleCustomer(new GoogleIdentity('g-1', 'a@example.com', 'Anna', true), '+393339998888', $later);
        $this->assertSame($first->id, $again->id);
        $this->assertSame('+393339998888', $again->phone);
        $this->assertSame('2027-02-01 10:00:00', $again->privacyConsentAt->format('Y-m-d H:i:s'));
        $this->assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM customers'));
    }

    public function test_search_by_name_and_phone_digits(): void
    {
        $rossi = $this->repo->create(new Customer(null, 'Maria Rossi', null, '+393331234567', null, null));
        $this->repo->create(new Customer(null, 'Luca Bianchi', null, '+393357778888', null, null));
        $this->assertSame([$rossi], array_map(fn ($c) => $c->id, $this->repo->search('ross')));
        $this->assertSame([$rossi], array_map(fn ($c) => $c->id, $this->repo->search('1234')));
        $this->assertSame([$rossi], array_map(fn ($c) => $c->id, $this->repo->search('333 123')));
        $this->assertSame([], $this->repo->search('12'));
        $this->assertCount(1, $this->repo->search('bianchi', 1));
    }

    public function test_search_treats_like_wildcards_literally(): void
    {
        $this->repo->create(new Customer(null, 'Maria', null, null, null, null));
        $this->assertSame([], $this->repo->search('%'));
    }

    public function test_manual_without_contacts_returns_null(): void
    {
        $this->assertNull($this->repo->findOrCreateManual('Anonima', null, null));
        $this->assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM customers'));
    }

    public function test_manual_reuses_customer_with_same_phone(): void
    {
        $a = $this->repo->findOrCreateManual('Maria', '+393331234567', null);
        $b = $this->repo->findOrCreateManual('Maria R.', '+393331234567', null);
        $this->assertSame($a->id, $b->id);
        $c = $this->repo->findOrCreateManual('Solo email', null, 'x@example.com');
        $this->assertSame('x@example.com', $c->email);
        $this->assertNotSame($a->id, $c->id);
    }

    /**
     * Regola di unione: con più clienti sullo stesso telefono (due account Google della stessa famiglia) vale il più
     * vecchio, cioè l'id più basso. È quello che findByPhone restituisce, a cui l'agenda collega gli appuntamenti
     * manuali, e la registrazione Google si unisce a un cliente esistente solo se quel cliente non ha già Google.
     */
    public function test_find_by_phone_with_duplicates_returns_lowest_id_and_merge_follows_it(): void
    {
        $mamma = $this->repo->registerGoogleCustomer(new GoogleIdentity('g-1', 'mamma@example.com', 'Mamma', true), '+393331234567', $this->now);
        $figlia = $this->repo->registerGoogleCustomer(new GoogleIdentity('g-2', 'figlia@example.com', 'Figlia', true), '+393331234567', $this->now);
        $this->assertGreaterThan($mamma->id, $figlia->id);

        $this->assertSame($mamma->id, $this->repo->findByPhone('+393331234567')->id);
        $this->assertSame($mamma->id, $this->repo->findOrCreateManual('Rossi', '+393331234567', null)->id);
        $terza = $this->repo->registerGoogleCustomer(new GoogleIdentity('g-3', 'nonna@example.com', 'Nonna', true), '+393331234567', $this->now);
        $this->assertNotContains($terza->id, [$mamma->id, $figlia->id]);
        $this->assertSame('g-1', $this->repo->findById($mamma->id)->googleSub);
    }
}

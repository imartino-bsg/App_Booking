<?php

declare(strict_types=1);

namespace App\Customers;

use App\Auth\GoogleIdentity;
use App\Db\Database;
use DateTimeImmutable;

/** I metodi che scrivono più righe non aprono transazioni: se serve, le apre il chiamante. */
final class CustomerRepository
{
    private const FORMAT = 'Y-m-d H:i:s';

    public function __construct(private Database $db)
    {
    }

    public function findById(int $id): ?Customer
    {
        return $this->fetch('id = ?', [$id]);
    }

    public function findByGoogleSub(string $sub): ?Customer
    {
        return $this->fetch('google_sub = ?', [$sub]);
    }

    /**
     * Con più clienti sullo stesso telefono (es. due account Google di una famiglia) restituisce il più vecchio
     * (id più basso): è a lui che si collegano gli appuntamenti manuali e con lui si unisce una registrazione
     * Google, se non ha già un account Google.
     */
    public function findByPhone(string $normalized): ?Customer
    {
        return $this->fetch('phone = ?', [$normalized]);
    }

    /**
     * Nome che contiene $q, oppure telefono che contiene le cifre di $q (se sono almeno 3).
     * @return list<Customer>
     */
    public function search(string $q, int $limit = 10): array
    {
        $q = trim($q);
        if ($q === '') {
            return [];
        }
        $where = 'name LIKE ?';
        $params = [self::like($q)];
        $digits = preg_replace('/\D/', '', $q);
        if (strlen($digits) >= 3) {
            $where .= ' OR phone LIKE ?';
            $params[] = self::like($digits);
        }
        $rows = $this->db->all(
            'SELECT * FROM customers WHERE ' . $where . ' ORDER BY name, id LIMIT ' . max(1, $limit),
            $params
        );
        return array_map([$this, 'hydrate'], $rows);
    }

    public function create(Customer $c): int
    {
        return $this->db->insert('customers', [
            'name' => $c->name,
            'email' => $c->email,
            'phone' => $c->phone,
            'google_sub' => $c->googleSub,
            'privacy_consent_at' => $c->privacyConsentAt?->format(self::FORMAT),
            'created_at' => (new DateTimeImmutable())->format(self::FORMAT),
        ]);
    }

    public function registerGoogleCustomer(GoogleIdentity $g, string $normalizedPhone, DateTimeImmutable $consentAt): Customer
    {
        $consent = $consentAt->format(self::FORMAT);

        $existing = $this->findByGoogleSub($g->sub);
        if ($existing !== null) {
            $this->db->update('customers', ['phone' => $normalizedPhone, 'privacy_consent_at' => $consent], ['id' => $existing->id]);
            return $this->findById($existing->id);
        }

        $byPhone = $this->findByPhone($normalizedPhone);
        if ($byPhone !== null && $byPhone->googleSub === null) {
            $this->db->update('customers', [
                'google_sub' => $g->sub,
                'email' => $g->email,
                'privacy_consent_at' => $consent,
            ], ['id' => $byPhone->id]);
            return $this->findById($byPhone->id);
        }

        $id = $this->db->insert('customers', [
            'name' => $g->name,
            'email' => $g->email,
            'phone' => $normalizedPhone,
            'google_sub' => $g->sub,
            'privacy_consent_at' => $consent,
            'created_at' => $consent,
        ]);
        return $this->findById($id);
    }

    /**
     * Contatti scritti dall'agenda: solo le chiavi presenti ('phone', 'email') cambiano, null cancella. La scheda
     * di un cliente Google non si tocca mai da qui (R22): i suoi contatti sono quelli che ha dato lui.
     * @param array{phone?: ?string, email?: ?string} $contacts
     */
    public function updateContacts(int $id, array $contacts): void
    {
        $row = array_intersect_key($contacts, ['phone' => true, 'email' => true]);
        $c = $this->findById($id);
        if ($row === [] || $c === null || $c->googleSub !== null) {
            return;
        }
        $this->db->update('customers', $row, ['id' => $id]);
    }

    /**
     * Registra una richiesta di cancellazione dati se l'ultima è di almeno $minHours ore fa (o non c'è): UPDATE
     * condizionale, quindi due richieste contemporanee non passano entrambe. False se il limite non lo consente.
     */
    public function claimDeletionRequest(int $id, DateTimeImmutable $now, int $minHours): bool
    {
        return $this->db->exec(
            'UPDATE customers SET deletion_requested_at = ?
             WHERE id = ? AND (deletion_requested_at IS NULL OR deletion_requested_at <= ?)',
            [$now->format(self::FORMAT), $id, $now->modify('-' . $minHours . ' hours')->format(self::FORMAT)]
        ) === 1;
    }

    /** Annulla la registrazione fatta da claimDeletionRequest() (invio non riuscito): si può riprovare subito. */
    public function releaseDeletionRequest(int $id, DateTimeImmutable $claimedAt): void
    {
        $this->db->exec(
            'UPDATE customers SET deletion_requested_at = NULL WHERE id = ? AND deletion_requested_at = ?',
            [$id, $claimedAt->format(self::FORMAT)]
        );
    }

    /** Vero se il cliente ha già inviato una richiesta di cancellazione negli ultimi $hours. */
    public function deletionRequestedWithin(int $id, DateTimeImmutable $now, int $hours): bool
    {
        return $this->db->value(
            'SELECT 1 FROM customers WHERE id = ? AND deletion_requested_at > ?',
            [$id, $now->modify('-' . $hours . ' hours')->format(self::FORMAT)]
        ) !== null;
    }

    /** Senza telefono né email non c'è nulla da archiviare: restituisce null. */
    public function findOrCreateManual(string $name, ?string $normalizedPhone, ?string $email): ?Customer
    {
        if ($normalizedPhone === null && $email === null) {
            return null;
        }
        if ($normalizedPhone !== null) {
            $existing = $this->findByPhone($normalizedPhone);
            if ($existing !== null) {
                return $existing;
            }
        }
        $id = $this->create(new Customer(null, $name, $email, $normalizedPhone, null, null));
        return $this->findById($id);
    }

    private static function like(string $text): string
    {
        return '%' . addcslashes($text, '\\%_') . '%';
    }

    private function fetch(string $where, array $params): ?Customer
    {
        $row = $this->db->one('SELECT * FROM customers WHERE ' . $where . ' ORDER BY id LIMIT 1', $params);
        return $row === null ? null : $this->hydrate($row);
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): Customer
    {
        return new Customer(
            (int) $row['id'],
            $row['name'],
            $row['email'],
            $row['phone'],
            $row['google_sub'],
            $row['privacy_consent_at'] === null ? null : new DateTimeImmutable($row['privacy_consent_at']),
        );
    }
}

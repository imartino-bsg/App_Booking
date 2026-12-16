<?php

declare(strict_types=1);

namespace App\Config;

use App\Db\Database;
use InvalidArgumentException;

/**
 * Impostazioni del titolare (tabella settings). Non apre transazioni proprie.
 * Cache per richiesta: la prima lettura carica tutte le chiavi con una sola query; set() la svuota. Dentro una
 * transazione si legge sempre dal database senza riempire la cache, così un rollback non lascia valori mai
 * salvati. fresh() rilegge dal database (es. dentro un lock).
 */
final class Settings
{
    public const DEFAULTS = [
        'grid_minutes' => '15',
        'min_notice_minutes' => '120',
        'max_window_days' => '60',
        'cancel_deadline_hours' => '24',
        'reminder_hours' => '24',
        'salon_description' => '',
        'salon_address' => '',
        'salon_phone' => '',
        'salon_whatsapp' => '',
        'salon_email' => '',
        'instagram_url' => '',
        'legal_name' => '',
        'vat_number' => '',
        'hero_photo' => '',
        'cron_last_run' => '',
    ];

    /** @var array<string,string>|null tutte le chiavi, valori salvati sopra i predefiniti */
    private ?array $cache = null;

    public function __construct(private readonly Database $db)
    {
    }

    public function get(string $name): string
    {
        $this->assertKnown($name);

        return $this->all()[$name];
    }

    /** Valore riletto dal database, ignorando la cache (che viene ricaricata). */
    public function fresh(string $name): string
    {
        $this->assertKnown($name);
        $this->cache = null;

        return $this->get($name);
    }

    public function int(string $name): int
    {
        return (int) $this->get($name);
    }

    public function set(string $name, string $value): void
    {
        $this->assertKnown($name);
        $this->db->exec(
            'INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
            [$name, $value]
        );
        $this->cache = null;
    }

    /** @return array<string,string> */
    public function all(): array
    {
        if ($this->cache !== null && !$this->db->pdo()->inTransaction()) {
            return $this->cache;
        }
        $out = self::DEFAULTS;
        foreach ($this->db->all('SELECT name, value FROM settings') as $row) {
            if (array_key_exists($row['name'], $out)) {
                $out[$row['name']] = (string) $row['value'];
            }
        }
        if (!$this->db->pdo()->inTransaction()) {
            $this->cache = $out;
        }

        return $out;
    }

    private function assertKnown(string $name): void
    {
        if (!array_key_exists($name, self::DEFAULTS)) {
            throw new InvalidArgumentException("Impostazione sconosciuta: {$name}");
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Config;

use App\Db\Database;
use InvalidArgumentException;

/** Impostazioni del titolare (tabella settings). Non apre transazioni proprie. */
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

    public function __construct(private readonly Database $db)
    {
    }

    public function get(string $name): string
    {
        $this->assertKnown($name);
        $value = $this->db->value('SELECT value FROM settings WHERE name = ?', [$name]);

        return $value === null ? self::DEFAULTS[$name] : (string) $value;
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
    }

    /** @return array<string,string> */
    public function all(): array
    {
        $out = self::DEFAULTS;
        foreach ($this->db->all('SELECT name, value FROM settings') as $row) {
            if (array_key_exists($row['name'], $out)) {
                $out[$row['name']] = (string) $row['value'];
            }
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

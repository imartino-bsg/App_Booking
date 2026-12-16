<?php

declare(strict_types=1);

namespace Tests\Integration\Config;

use App\Config\Settings;
use InvalidArgumentException;
use Tests\Support\DbTestCase;

final class SettingsTest extends DbTestCase
{
    public function test_returns_defaults(): void
    {
        $s = new Settings(self::$db);
        $this->assertSame(15, $s->int('grid_minutes'));
        $this->assertSame('', $s->get('salon_address'));
    }

    public function test_set_overrides_default_and_updates_again(): void
    {
        $s = new Settings(self::$db);
        $s->set('grid_minutes', '30');
        $this->assertSame(30, $s->int('grid_minutes'));
        $s->set('grid_minutes', '10');
        $this->assertSame(10, $s->int('grid_minutes'));
        $this->assertSame('10', $s->all()['grid_minutes']);
        $this->assertSame('60', $s->all()['max_window_days']);
    }

    public function test_unknown_name_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Settings(self::$db))->get('nope');
    }

    public function test_set_unknown_name_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Settings(self::$db))->set('nope', 'x');
    }

    /** Istruzioni preparate eseguite su questa connessione (Settings usa solo query preparate). */
    private function executed(): int
    {
        return (int) self::$db->pdo()->query("SHOW SESSION STATUS LIKE 'Com_stmt_execute'")->fetch()['Value'];
    }

    public function test_all_keys_are_loaded_with_one_query_per_request(): void
    {
        self::$db->insert('settings', ['name' => 'grid_minutes', 'value' => '30']);
        $s = new Settings(self::$db);
        $first = $this->executed();
        $before = $this->executed();
        $overhead = $before - $first; // anche la lettura del contatore è un'istruzione preparata

        $this->assertSame(30, $s->int('grid_minutes'));
        $this->assertSame('120', $s->get('min_notice_minutes'));
        $this->assertSame('', $s->get('salon_address'));
        $this->assertSame('30', $s->all()['grid_minutes']);

        $this->assertSame(1, $this->executed() - $before - $overhead);
    }

    public function test_set_invalidates_the_cache(): void
    {
        $s = new Settings(self::$db);
        $this->assertSame('15', $s->get('grid_minutes'));
        $s->set('grid_minutes', '20');
        $this->assertSame('20', $s->get('grid_minutes'));
        $this->assertSame('20', $s->all()['grid_minutes']);
    }

    public function test_cache_follows_a_rolled_back_set(): void
    {
        $s = new Settings(self::$db);
        $s->get('grid_minutes');
        try {
            self::$db->transaction(function () use ($s): void {
                $s->set('grid_minutes', '45');
                $this->assertSame('45', $s->get('grid_minutes'));
                throw new \RuntimeException('annulla');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame('15', $s->get('grid_minutes'));
    }

    public function test_fresh_reads_past_the_cache(): void
    {
        $s = new Settings(self::$db);
        $this->assertSame('', $s->get('cron_last_run'));
        (new Settings(self::$db))->set('cron_last_run', '123'); // un'altra richiesta
        $this->assertSame('', $s->get('cron_last_run'), 'cache della richiesta');
        $this->assertSame('123', $s->fresh('cron_last_run'));
        $this->assertSame('123', $s->get('cron_last_run'));
    }
}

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
}

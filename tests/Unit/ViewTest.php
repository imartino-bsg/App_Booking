<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\View;
use PHPUnit\Framework\TestCase;

final class ViewTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/view_' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->dir);
    }

    public function test_escapes_html(): void
    {
        $this->assertSame('&lt;b&gt;&quot;', View::e('<b>"'));
    }

    public function test_renders_template_with_data(): void
    {
        file_put_contents($this->dir . '/t.php', 'Ciao <?= $e($nome) ?>');
        $this->assertSame('Ciao &lt;x&gt;', (new View($this->dir))->render('t', ['nome' => '<x>']));
    }

    public function test_globals_are_available_and_data_overrides(): void
    {
        file_put_contents($this->dir . '/g.php', '<?= $e($a) ?>-<?= $e($b) ?>');
        $v = new View($this->dir, ['a' => 'g', 'b' => 'g']);
        $this->assertSame('g-d', $v->render('g', ['b' => 'd']));
    }
}

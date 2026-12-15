<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Config\InstallConfig;
use App\Support\Branding;
use PHPUnit\Framework\TestCase;

final class BrandingTest extends TestCase
{
    private function make(array $branding): Branding
    {
        $path = sys_get_temp_dir() . '/brand_' . bin2hex(random_bytes(5)) . '.php';
        InstallConfig::write($path, ['branding' => $branding]);
        $c = InstallConfig::load($path);
        unlink($path);

        return new Branding($c);
    }

    public function test_defaults(): void
    {
        $b = $this->make([]);
        $this->assertSame('Salone', $b->salonName());
        $this->assertSame('#1f2937', $b->primaryColor());
        $this->assertSame('#d4a373', $b->accentColor());
        $this->assertStringStartsWith('system-ui', $b->fontStack());
        $this->assertNull($b->logoUrl('/sub'));
    }

    public function test_valid_colors_are_used(): void
    {
        $b = $this->make(['color_primary' => '#AA00bb', 'color_accent' => '#112233', 'salon_name' => 'Rosa']);
        $this->assertSame('#AA00bb', $b->primaryColor());
        $this->assertSame('#112233', $b->accentColor());
        $this->assertSame('Rosa', $b->salonName());
    }

    public function test_invalid_colors_fall_back(): void
    {
        $b = $this->make(['color_primary' => 'red;}', 'color_accent' => '#12345']);
        $this->assertSame('#1f2937', $b->primaryColor());
        $this->assertSame('#d4a373', $b->accentColor());
    }

    public function test_font_mapping(): void
    {
        $this->assertStringStartsWith('Georgia', $this->make(['font' => 'elegante'])->fontStack());
        $this->assertStringStartsWith('"Palatino Linotype"', $this->make(['font' => 'classico'])->fontStack());
        $this->assertStringStartsWith('system-ui', $this->make(['font' => 'moderno'])->fontStack());
        $this->assertStringStartsWith('system-ui', $this->make(['font' => 'boh'])->fontStack());
    }

    public function test_logo_url(): void
    {
        $this->assertSame('/sub/media/logo.png', $this->make(['logo' => 'logo.png'])->logoUrl('/sub'));
        $this->assertSame('/media/logo.png', $this->make(['logo' => 'logo.png'])->logoUrl(''));
    }

    public function test_css_variables_are_raw_and_validated(): void
    {
        $css = $this->make(['color_primary' => '#aa1122', 'color_accent' => 'x;}'])->cssVariables();
        $this->assertSame(
            ':root{--color-primary:#aa1122;--color-accent:#d4a373;--font-body:system-ui, -apple-system, "Segoe UI", Roboto, sans-serif}',
            $css
        );
    }
}

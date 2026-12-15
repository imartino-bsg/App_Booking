<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\Uploads;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class UploadsTest extends TestCase
{
    public const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private string $dir;
    /** @var list<string> */
    private array $tmp = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/uploads_' . bin2hex(random_bytes(5));
        // I file di prova non sono "caricati" via HTTP: il passo di spostamento è sostituito.
        Uploads::useMover(static fn (string $from, string $to): bool => rename($from, $to));
    }

    protected function tearDown(): void
    {
        Uploads::useMover(null);
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
        foreach ($this->tmp as $t) {
            if (is_file($t)) {
                unlink($t);
            }
        }
    }

    /** @return array<string,mixed> */
    private function file(string $content, int $error = UPLOAD_ERR_OK): array
    {
        $path = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($path, $content);
        $this->tmp[] = $path;

        return ['name' => 'foto.png', 'type' => 'image/png', 'tmp_name' => $path, 'error' => $error, 'size' => strlen($content)];
    }

    public function test_rejects_non_image(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Formato non supportato: usa JPG, PNG o WebP.');
        Uploads::store($this->file('<?php echo 1;'), $this->dir);
    }

    public function test_rejects_oversized(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Il file supera 5 MB.');
        Uploads::store($this->file(base64_decode(self::PNG)), $this->dir, ['image/png'], 10);
    }

    public function test_rejects_php_upload_size_error(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Il file supera 5 MB.');
        Uploads::store($this->file('', UPLOAD_ERR_INI_SIZE), $this->dir);
    }

    public function test_stores_with_random_name(): void
    {
        $a = Uploads::store($this->file(base64_decode(self::PNG)), $this->dir);
        $b = Uploads::store($this->file(base64_decode(self::PNG)), $this->dir);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}\.png$/', $a);
        $this->assertNotSame($a, $b);
        $this->assertFileExists($this->dir . '/' . $a);
        $this->assertSame(base64_decode(self::PNG), file_get_contents($this->dir . '/' . $a));
    }

    public function test_extension_comes_from_real_content_not_client_name(): void
    {
        $f = $this->file(base64_decode(self::PNG));
        $f['name'] = 'evil.php';
        $this->assertStringEndsWith('.png', Uploads::store($f, $this->dir));
    }

    public function test_production_mover_refuses_files_not_uploaded_via_http(): void
    {
        Uploads::useMover(null);
        $this->expectException(InvalidArgumentException::class);
        Uploads::store($this->file(base64_decode(self::PNG)), $this->dir);
    }
}

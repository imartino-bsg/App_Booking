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
    private Uploads $uploads;
    /** @var list<string> */
    private array $tmp = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/uploads_' . bin2hex(random_bytes(5));
        // I file di prova non sono "caricati" via HTTP: il passo di spostamento è sostituito (per questa istanza).
        $this->uploads = new Uploads($this->dir, static fn (string $from, string $to): bool => rename($from, $to));
    }

    protected function tearDown(): void
    {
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
        $this->uploads->store($this->file('<?php echo 1;'));
    }

    public function test_rejects_oversized(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Il file supera 5 MB.');
        $this->uploads->store($this->file(base64_decode(self::PNG)), ['image/png'], 10);
    }

    public function test_rejects_php_upload_size_error(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Il file supera 5 MB.');
        $this->uploads->store($this->file('', UPLOAD_ERR_INI_SIZE));
    }

    public function test_stores_with_random_name(): void
    {
        $a = $this->uploads->store($this->file(base64_decode(self::PNG)));
        $b = $this->uploads->store($this->file(base64_decode(self::PNG)));

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}\.png$/', $a);
        $this->assertNotSame($a, $b);
        $this->assertFileExists($this->dir . '/' . $a);
        $this->assertSame(base64_decode(self::PNG), file_get_contents($this->dir . '/' . $a));
    }

    public function test_extension_comes_from_real_content_not_client_name(): void
    {
        $f = $this->file(base64_decode(self::PNG));
        $f['name'] = 'evil.php';
        $this->assertStringEndsWith('.png', $this->uploads->store($f));
    }

    public function test_production_mover_refuses_files_not_uploaded_via_http(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Uploads($this->dir))->store($this->file(base64_decode(self::PNG)));
    }

    public function test_delete_removes_only_generated_names_inside_the_folder(): void
    {
        $name = $this->uploads->store($this->file(base64_decode(self::PNG)));
        $outside = tempnam(sys_get_temp_dir(), 'keep');
        $this->tmp[] = $outside;
        foreach ([null, '', '../' . basename($outside), basename($outside), 'abc.php'] as $bad) {
            $this->uploads->delete($bad);
        }
        $this->assertFileExists($outside);
        $this->assertFileExists($this->dir . '/' . $name);

        $this->uploads->delete($name);
        $this->assertFileDoesNotExist($this->dir . '/' . $name);
        $this->uploads->delete($name); // già tolto: nessun errore
    }
}

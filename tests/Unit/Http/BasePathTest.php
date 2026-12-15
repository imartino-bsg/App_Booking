<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Http\Request;
use App\View;
use PHPUnit\Framework\TestCase;

final class BasePathTest extends TestCase
{
    public function test_root_install_has_empty_base_path(): void
    {
        $this->assertSame('', Request::basePath('/index.php'));
    }

    public function test_subfolder_install(): void
    {
        $this->assertSame('/salone', Request::basePath('/salone/index.php'));
        $this->assertSame('/a/b', Request::basePath('/a/b/index.php'));
    }

    public function test_layout_asset_urls_are_absolute_from_base_path(): void
    {
        $view = new View(__DIR__ . '/../../../templates', ['basePath' => '/salone']);
        $html = $view->render('layout/public', ['title' => 'T']);
        $this->assertStringContainsString('href="/salone/assets/css/base.css"', $html);
        $root = (new View(__DIR__ . '/../../../templates', ['basePath' => '']))->render('layout/public');
        $this->assertStringContainsString('href="/assets/css/base.css"', $root);
    }
}

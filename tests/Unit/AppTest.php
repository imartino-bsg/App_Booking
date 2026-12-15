<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\App;
use App\Http\Request;
use PHPUnit\Framework\TestCase;

final class AppTest extends TestCase
{
    public function test_unknown_route_returns_404(): void
    {
        $app = new App([]);
        $this->assertSame(404, $app->handle(new Request('GET', '/nope'))->status);
    }
}

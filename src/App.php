<?php

declare(strict_types=1);

namespace App;

use App\Http\Request;
use App\Http\Response;
use App\Http\Router;

final class App
{
    private Router $router;

    /** @param array<string,mixed> $config (Task 3: diventa InstallConfig) */
    public function __construct(private readonly array $config = [])
    {
        $this->router = new Router();
        $this->registerRoutes();
    }

    public function router(): Router
    {
        return $this->router;
    }

    public function handle(Request $r): Response
    {
        return $this->router->dispatch($r);
    }

    /** Ogni task successivo registra qui le sue rotte. */
    private function registerRoutes(): void
    {
    }
}

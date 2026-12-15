<?php

declare(strict_types=1);

namespace App;

use App\Config\InstallConfig;
use App\Db\Database;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use RuntimeException;

final class App
{
    private Router $router;
    private View $view;
    private ?Database $db = null;
    private readonly string $basePath;

    public function __construct(
        private readonly InstallConfig $config,
        private readonly string $root = __DIR__ . '/..',
    ) {
        date_default_timezone_set((string) $config->get('app.timezone', 'Europe/Rome'));
        $this->basePath = Request::basePath((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
        $this->view = new View($this->root . '/templates', ['basePath' => $this->basePath]);
        $this->router = new Router();
        $this->registerRoutes();
    }

    public function router(): Router
    {
        return $this->router;
    }

    public function config(): InstallConfig
    {
        return $this->config;
    }

    public function view(): View
    {
        return $this->view;
    }

    public function basePath(): string
    {
        return $this->basePath;
    }

    /** Connessione al database, aperta solo alla prima richiesta; richiede l'app installata. */
    public function db(): Database
    {
        if (!$this->config->isInstalled()) {
            throw new RuntimeException('Applicazione non installata: database non disponibile.');
        }

        return $this->db ??= Database::connect(
            (string) $this->config->get('db.dsn'),
            (string) $this->config->get('db.user', ''),
            (string) $this->config->get('db.pass', ''),
        );
    }

    public function handle(Request $r): Response
    {
        if (!$this->config->isInstalled() && $r->path !== '/install' && !str_starts_with($r->path, '/assets/')) {
            return Response::redirect($this->basePath . '/install');
        }

        return $this->router->dispatch($r);
    }

    /** Ogni task successivo registra qui le sue rotte. */
    private function registerRoutes(): void
    {
    }
}

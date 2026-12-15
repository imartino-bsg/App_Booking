<?php

declare(strict_types=1);

namespace App\Http;

final class Router
{
    /** @var list<array{method:string,regex:string,handler:callable}> */
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler): void
    {
        $regex = preg_replace_callback(
            '/\{([a-zA-Z_][a-zA-Z0-9_]*)\}|([^{]+)/',
            static fn(array $m): string => isset($m[1]) && $m[1] !== ''
                ? '(?P<' . $m[1] . '>[^/]+?)'
                : preg_quote($m[2], '#'),
            $pattern,
        );
        $this->routes[] = [
            'method' => strtoupper($method),
            'regex' => '#^' . $regex . '$#',
            'handler' => $handler,
        ];
    }

    public function dispatch(Request $r): Response
    {
        $pathMatched = false;
        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $r->path, $m)) {
                continue;
            }
            $pathMatched = true;
            if ($route['method'] !== strtoupper($r->method)) {
                continue;
            }
            $params = [];
            foreach ($m as $k => $v) {
                if (is_string($k)) {
                    $params[$k] = $v;
                }
            }

            return ($route['handler'])($r->withParams($params));
        }

        return $pathMatched
            ? Response::html('Metodo non consentito', 405)
            : Response::html('Pagina non trovata', 404);
    }
}

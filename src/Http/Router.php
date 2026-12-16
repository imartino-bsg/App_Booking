<?php

declare(strict_types=1);

namespace App\Http;

use LogicException;

final class Router
{
    /** @var list<array{method:string,regex:string,handler:callable}> */
    private array $routes = [];

    /** @throws LogicException se il percorso ripete un segnaposto (errore di programmazione, visto in sviluppo) */
    public function add(string $method, string $pattern, callable $handler): void
    {
        preg_match_all('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', $pattern, $names);
        $dupes = array_unique(array_diff_assoc($names[1], array_unique($names[1])));
        if ($dupes !== []) {
            throw new LogicException("Rotta {$pattern}: segnaposto ripetuto {" . implode('}, {', $dupes) . '}');
        }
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

    /** HEAD senza una rotta propria è servito dalla rotta GET: stesso stato e stessi header, corpo vuoto. */
    public function dispatch(Request $r): Response
    {
        $method = strtoupper($r->method);
        $res = $this->match($r, $method);
        if ($res !== null) {
            return $res;
        }
        if ($method === 'HEAD') {
            $get = $this->match($r, 'GET');
            if ($get !== null) {
                return new Response($get->status, '', $get->headers);
            }
        }

        return $this->pathExists($r->path)
            ? Response::html('Metodo non consentito', 405)
            : Response::html('Pagina non trovata', 404);
    }

    private function match(Request $r, string $method): ?Response
    {
        foreach ($this->routes as $route) {
            if ($route['method'] !== $method || !preg_match($route['regex'], $r->path, $m)) {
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

        return null;
    }

    private function pathExists(string $path): bool
    {
        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $path) === 1) {
                return true;
            }
        }

        return false;
    }
}

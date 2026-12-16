<?php

declare(strict_types=1);

namespace App\Http;

use Closure;
use LogicException;

/**
 * Le richieste HEAD senza una rotta propria eseguono l'handler GET e ne scartano il corpo: gli handler GET devono
 * quindi essere sicuri da ripetere. Le rotte GET che consumano uno stato (es. lo "state" OAuth di Google) vanno
 * registrate con noHead: true e a una HEAD rispondono 405 senza eseguire niente. Le pagine che leggono e
 * cancellano un messaggio flash restano ammesse: una HEAD può consumare il messaggio, perdita accettata.
 */
final class Router
{
    /** @var list<array{method:string,regex:string,handler:callable,noHead:bool}> */
    private array $routes = [];
    /** @var Closure(Request):Response */
    private Closure $notFound;
    /** @var Closure(Request):Response */
    private Closure $notAllowed;

    /**
     * @param (Closure(Request):Response)|null $notFound risposta 404 (predefinita: testo semplice)
     * @param (Closure(Request):Response)|null $notAllowed risposta 405 (predefinita: testo semplice)
     */
    public function __construct(?Closure $notFound = null, ?Closure $notAllowed = null)
    {
        $this->notFound = $notFound ?? static fn (Request $r): Response => Response::html('Pagina non trovata', 404);
        $this->notAllowed = $notAllowed ?? static fn (Request $r): Response => Response::html('Metodo non consentito', 405);
    }

    /**
     * @param bool $noHead la rotta GET consuma uno stato: una HEAD riceve 405 invece di eseguirla
     * @throws LogicException se il percorso ripete un segnaposto (errore di programmazione, visto in sviluppo)
     */
    public function add(string $method, string $pattern, callable $handler, bool $noHead = false): void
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
            'noHead' => $noHead,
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
            $get = $this->match($r, 'GET', true);
            if ($get !== null) {
                return new Response($get->status, '', $get->headers);
            }
        }

        $allowed = $this->allowedMethods($r->path);
        if ($allowed === []) {
            return ($this->notFound)($r);
        }
        $res = ($this->notAllowed)($r);

        return new Response($res->status, $res->body, $res->headers + ['Allow' => implode(', ', $allowed)]);
    }

    private function match(Request $r, string $method, bool $forHead = false): ?Response
    {
        foreach ($this->routes as $route) {
            if ($route['method'] !== $method || !preg_match($route['regex'], $r->path, $m)) {
                continue;
            }
            if ($forHead && $route['noHead']) {
                return null;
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

    /**
     * Metodi con una rotta per il percorso, in ordine alfabetico, per l'header Allow della 405; HEAD compare se c'è
     * una rotta GET che lo ammette. Vuoto se il percorso non esiste.
     * @return list<string>
     */
    private function allowedMethods(string $path): array
    {
        $methods = [];
        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $path) !== 1) {
                continue;
            }
            $methods[$route['method']] = true;
            if ($route['method'] === 'GET' && !$route['noHead']) {
                $methods['HEAD'] = true;
            }
        }
        $list = array_keys($methods);
        sort($list);

        return $list;
    }
}

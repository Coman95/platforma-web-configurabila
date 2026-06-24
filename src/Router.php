<?php

/**
 * Router.php
 * Mapare simpla METHOD + cale -> handler (callable).
 * Suporta parametri de tip {slug} in cale.
 */
class Router
{
    /** @var array<int, array{method:string, pattern:string, handler:callable}> */
    private $routes = [];

    public function get(string $pattern, callable $handler): void
    {
        $this->add('GET', $pattern, $handler);
    }

    public function post(string $pattern, callable $handler): void
    {
        $this->add('POST', $pattern, $handler);
    }

    private function add(string $method, string $pattern, callable $handler): void
    {
        $this->routes[] = [
            'method'  => $method,
            'pattern' => $pattern,
            'handler' => $handler,
        ];
    }

    /**
     * Potriveste cererea curenta si executa handler-ul.
     */
    public function dispatch(string $method, string $uri): void
    {
        // Elimina query string si trailing slash (pastreaza "/").
        $path = parse_url($uri, PHP_URL_PATH) ?? '/';
        $path = rtrim($path, '/');
        if ($path === '') {
            $path = '/';
        }

        foreach ($this->routes as $route) {
            if ($route['method'] !== $method) {
                continue;
            }

            $regex = $this->patternToRegex($route['pattern']);
            if (preg_match($regex, $path, $matches)) {
                // Pastreaza doar parametrii numiti.
                $params = array_filter(
                    $matches,
                    'is_string',
                    ARRAY_FILTER_USE_KEY
                );
                call_user_func($route['handler'], $params);
                return;
            }
        }

        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Ruta inexistenta: ' . $method . ' ' . $path]);
    }

    private function patternToRegex(string $pattern): string
    {
        $pattern = rtrim($pattern, '/');
        if ($pattern === '') {
            $pattern = '/';
        }
        // {slug} -> grup numit care nu contine "/"
        $regex = preg_replace('#\{(\w+)\}#', '(?<$1>[^/]+)', $pattern);
        return '#^' . $regex . '$#';
    }
}

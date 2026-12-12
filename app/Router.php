<?php

declare(strict_types=1);

namespace Vinyle;

/** Routeur minimal : motif littéral avec segments {nom}. */
final class Router
{
    /** @var list<array{method: string, regex: string, keys: list<string>, handler: callable}> */
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler): void
    {
        $keys = [];
        $regex = preg_replace_callback(
            '/\{([a-zA-Z_]+)\}/',
            static function (array $match) use (&$keys): string {
                $keys[] = $match[1];

                return '([A-Za-z0-9._-]+)';
            },
            $pattern,
        );

        $this->routes[] = [
            'method' => strtoupper($method),
            'regex' => '#^' . $regex . '$#',
            'keys' => $keys,
            'handler' => $handler,
        ];
    }

    public function dispatch(string $method, string $path): bool
    {
        foreach ($this->routes as $route) {
            if ($route['method'] !== $method) {
                continue;
            }
            if (!preg_match($route['regex'], $path, $matches)) {
                continue;
            }
            array_shift($matches);
            $params = [];
            foreach ($route['keys'] as $index => $key) {
                $params[$key] = $matches[$index] ?? null;
            }
            ($route['handler'])($params);
            return true;
        }

        return false;
    }

    /** @return list<string> */
    public function methodsFor(string $path): array
    {
        $found = [];
        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $path)) {
                $found[] = $route['method'];
            }
        }

        return $found;
    }
}

<?php

declare(strict_types=1);

namespace Hayat\Core\Http;

final class Router
{
    /** @var list<array{method: string, pattern: string, handler: callable}> */
    private array $routes = [];

    /** @param callable(Request, array<string, string>): Response $handler */
    public function add(string $method, string $path, callable $handler): void
    {
        if (!str_starts_with($path, '/')) {
            throw new \InvalidArgumentException('Route paths must start with /.');
        }

        $pattern = preg_replace_callback('/\{([a-zA-Z][a-zA-Z0-9_]*)\}/', static fn (array $match): string => '(?P<' . $match[1] . '>[^/]+)', $path);
        $this->routes[] = ['method' => strtoupper($method), 'pattern' => '#^' . $pattern . '$#D', 'handler' => $handler];
    }

    /** @param callable(Request, array<string, string>): Response $handler */
    public function get(string $path, callable $handler): void
    {
        $this->add('GET', $path, $handler);
    }

    /** @param callable(Request, array<string, string>): Response $handler */
    public function post(string $path, callable $handler): void
    {
        $this->add('POST', $path, $handler);
    }

    /** @param callable(Request, array<string, string>): Response $handler */
    public function put(string $path, callable $handler): void
    {
        $this->add('PUT', $path, $handler);
    }

    /** @param callable(Request, array<string, string>): Response $handler */
    public function delete(string $path, callable $handler): void
    {
        $this->add('DELETE', $path, $handler);
    }

    public function dispatch(Request $request): Response
    {
        $allowed = [];
        foreach ($this->routes as $route) {
            if (!preg_match($route['pattern'], $request->path, $matches)) {
                continue;
            }
            $allowed[] = $route['method'];
            if ($route['method'] !== $request->method) {
                continue;
            }

            $params = [];
            foreach ($matches as $key => $value) {
                if (is_string($key)) {
                    $params[$key] = rawurldecode($value);
                }
            }

            $response = ($route['handler'])($request, $params);
            if (!$response instanceof Response) {
                throw new \LogicException('Route handlers must return a Response instance.');
            }

            return $response;
        }

        if ($allowed !== []) {
            throw new HttpException(405, 'method_not_allowed', 'The HTTP method is not allowed for this endpoint.', ['allowed' => array_values(array_unique($allowed))]);
        }

        throw new HttpException(404, 'route_not_found', 'The requested API endpoint was not found.');
    }
}

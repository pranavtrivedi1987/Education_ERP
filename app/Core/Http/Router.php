<?php

declare(strict_types=1);

namespace EducationERP\Core\Http;

use RuntimeException;

final class Router
{
    /** @var array<string, callable(Request): Response> */
    private array $routes = [];

    public function get(string $path, callable $handler): void
    {
        $this->add('GET', $path, $handler);
    }

    public function post(string $path, callable $handler): void
    {
        $this->add('POST', $path, $handler);
    }

    public function add(string $method, string $path, callable $handler): void
    {
        $method = strtoupper($method);
        $path = '/' . trim($path, '/');
        $path = $path === '/' ? '/' : $path;
        $key = $method . ' ' . $path;

        if (isset($this->routes[$key])) {
            throw new RuntimeException(sprintf('Route "%s" is already registered.', $key));
        }

        $this->routes[$key] = $handler;
    }

    public function dispatch(Request $request): Response
    {
        $key = $request->method() . ' ' . $request->path();
        $handler = $this->routes[$key] ?? null;

        if ($handler === null) {
            return Response::json(['error' => 'not_found'], 404);
        }

        $response = $handler($request);

        if (!$response instanceof Response) {
            throw new RuntimeException('Route handlers must return an HTTP Response.');
        }

        return $response;
    }
}

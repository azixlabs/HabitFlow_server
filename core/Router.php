<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Простой маршрутизатор: шаблоны вида /api/habits/{id} превращаются в регулярные выражения.
 * Поддерживает группы с общим префиксом и цепочкой middleware.
 */
final class Router
{
    private array $routes = [];
    private string $prefix = '';
    private array $groupMiddleware = [];

    public function get(string $path, array $handler, array $middleware = []): void
    {
        $this->add('GET', $path, $handler, $middleware);
    }

    public function post(string $path, array $handler, array $middleware = []): void
    {
        $this->add('POST', $path, $handler, $middleware);
    }

    public function put(string $path, array $handler, array $middleware = []): void
    {
        $this->add('PUT', $path, $handler, $middleware);
    }

    public function patch(string $path, array $handler, array $middleware = []): void
    {
        $this->add('PATCH', $path, $handler, $middleware);
    }

    public function delete(string $path, array $handler, array $middleware = []): void
    {
        $this->add('DELETE', $path, $handler, $middleware);
    }

    /** Группа маршрутов с общим префиксом и middleware. */
    public function group(string $prefix, array $middleware, callable $routes): void
    {
        $previousPrefix = $this->prefix;
        $previousMiddleware = $this->groupMiddleware;

        $this->prefix .= $prefix;
        $this->groupMiddleware = array_merge($this->groupMiddleware, $middleware);
        $routes($this);

        $this->prefix = $previousPrefix;
        $this->groupMiddleware = $previousMiddleware;
    }

    private function add(string $method, string $path, array $handler, array $middleware): void
    {
        $full = '/' . trim($this->prefix . $path, '/');
        $regex = preg_replace('#\{([a-z_]+)\}#', '(?P<$1>[^/]+)', $full);

        $this->routes[] = [
            'method'     => $method,
            'regex'      => '#^' . $regex . '$#u',
            'handler'    => $handler,
            'middleware' => array_merge($this->groupMiddleware, $middleware),
        ];
    }

    /** Находит маршрут и выполняет его через цепочку middleware. */
    public function dispatch(Request $request): Response
    {
        $allowed = [];

        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $request->path, $matches)) {
                continue;
            }
            if ($route['method'] !== $request->method) {
                $allowed[] = $route['method'];
                continue;
            }

            $request->params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
            [$class, $action] = $route['handler'];

            $core = static fn (Request $req): Response => (new $class())->$action($req);

            // Собираем «луковицу» middleware: последний в списке выполняется ближе всего к контроллеру
            $pipeline = array_reduce(
                array_reverse($route['middleware']),
                static fn (callable $next, string $mw) => static fn (Request $req) => (new $mw())->handle($req, $next),
                $core
            );

            return $pipeline($request);
        }

        if ($allowed !== []) {
            throw new HttpException(405, 'METHOD_NOT_ALLOWED', 'Метод не поддерживается', [], [
                'Allow' => implode(', ', array_unique($allowed)),
            ]);
        }

        throw HttpException::notFound('Маршрут не найден');
    }
}

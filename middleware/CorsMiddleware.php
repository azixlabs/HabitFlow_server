<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Config;
use App\Core\Request;
use App\Core\Response;

/**
 * CORS: разрешаем запросы только с адресов фронтенда из FRONTEND_URL.
 * Credentials = true — браузер отправляет сессионную cookie.
 * Preflight-запросы (OPTIONS) обрабатываются сразу, без маршрутизации.
 */
final class CorsMiddleware implements Middleware
{
    private ?string $origin = null;

    public function handle(Request $request, callable $next): Response
    {
        $origin = $request->header('origin');
        if ($origin !== null && in_array($origin, Config::get('app.cors_origins', []), true)) {
            $this->origin = $origin;
        }

        if ($request->method === 'OPTIONS') {
            return $this->applyHeaders(Response::noContent())
                ->withHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS')
                ->withHeader('Access-Control-Allow-Headers', 'Content-Type, X-CSRF-Token, X-Requested-With, Accept')
                ->withHeader('Access-Control-Max-Age', '86400');
        }

        return $this->applyHeaders($next($request));
    }

    public function applyHeaders(Response $response): Response
    {
        if ($this->origin === null && isset($_SERVER['HTTP_ORIGIN'])
            && in_array($_SERVER['HTTP_ORIGIN'], Config::get('app.cors_origins', []), true)) {
            $this->origin = $_SERVER['HTTP_ORIGIN'];
        }

        if ($this->origin !== null) {
            $response->withHeader('Access-Control-Allow-Origin', $this->origin)
                ->withHeader('Access-Control-Allow-Credentials', 'true')
                ->withHeader('Vary', 'Origin');
        }
        return $response;
    }
}

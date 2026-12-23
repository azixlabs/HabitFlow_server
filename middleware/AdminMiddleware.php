<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;

/**
 * Ограничение доступа по роли: маршрут доступен только администратору.
 * Должен стоять после AuthMiddleware.
 */
final class AdminMiddleware implements Middleware
{
    public function handle(Request $request, callable $next): Response
    {
        if (($request->user['role'] ?? null) !== 'admin') {
            throw HttpException::forbidden('Раздел доступен только администраторам');
        }
        return $next($request);
    }
}

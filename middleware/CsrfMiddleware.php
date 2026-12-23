<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;

/**
 * Защита от CSRF (Synchronizer Token Pattern).
 * Для POST/PUT/PATCH/DELETE клиент обязан передать заголовок X-CSRF-Token,
 * совпадающий с токеном, сохранённым в серверной сессии.
 * Сторонний сайт не может прочитать токен (его выдаёт только API с CORS-ограничением),
 * поэтому не может и подделать запрос от имени пользователя.
 */
final class CsrfMiddleware implements Middleware
{
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function handle(Request $request, callable $next): Response
    {
        if (!in_array($request->method, self::SAFE_METHODS, true)) {
            $token = (string) $request->header('x-csrf-token');
            $expected = (string) Session::get('csrf_token', '');

            if ($expected === '' || $token === '' || !hash_equals($expected, $token)) {
                throw new HttpException(403, 'CSRF_TOKEN_MISMATCH', 'Сессия устарела. Обновите страницу и повторите действие.');
            }
        }

        return $next($request);
    }
}

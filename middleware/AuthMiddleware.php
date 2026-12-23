<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Models\User;

/**
 * Проверка авторизации: пользователь из сессии должен существовать и не быть заблокированным.
 * Найденный пользователь (вместе с настройками) кладётся в $request->user.
 */
final class AuthMiddleware implements Middleware
{
    public function handle(Request $request, callable $next): Response
    {
        $userId = Session::get('user_id');
        if (!is_int($userId)) {
            throw HttpException::unauthorized();
        }

        $users = new User();
        $user = $users->findWithSettings($userId);

        if ($user === null) {
            Session::destroy();
            throw HttpException::unauthorized();
        }

        if ($user['status'] === 'blocked') {
            Session::destroy();
            throw new HttpException(403, 'ACCOUNT_BLOCKED', 'Аккаунт заблокирован администратором');
        }

        $users->touchActivity($userId, $user['last_active_at']);
        $request->user = $user;

        return $next($request);
    }
}

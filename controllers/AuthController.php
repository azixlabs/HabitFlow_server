<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Controller;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Models\LoginAttempt;
use App\Models\Notification;
use App\Models\User;
use App\Services\GamificationService;

final class AuthController extends Controller
{
    /** GET /api/auth/csrf — выдаёт CSRF-токен текущей сессии. */
    public function csrf(Request $request): Response
    {
        return Response::json(['csrf_token' => Session::csrfToken()]);
    }

    /** POST /api/auth/register */
    public function register(Request $request): Response
    {
        $attempts = new LoginAttempt();
        if ($attempts->recentRegistrations($request->ip, 60) >= (int) Config::get('app.rate_limit.register_per_hour')) {
            throw new HttpException(429, 'TOO_MANY_REQUESTS', 'Слишком много регистраций с этого адреса. Попробуйте через час.', [], ['Retry-After' => '3600']);
        }

        $data = $this->validate($request, [
            'first_name' => 'required|string|min:2|max:60',
            'last_name'  => 'nullable|string|max:60',
            'email'      => 'required|email|max:190',
            'password'   => 'required|password',
            'timezone'   => 'nullable|timezone',
        ]);

        $users = new User();
        if ($users->emailExists($data['email'])) {
            throw HttpException::unprocessable('Этот email уже зарегистрирован', ['email' => ['Email: пользователь с таким адресом уже существует']]);
        }

        $userId = $users->create($data);
        $attempts->record($request->ip, $data['email'], 'register', true);

        (new Notification())->create(
            $userId,
            'system',
            'Добро пожаловать в HabitFlow',
            'Начните с одной-двух привычек — так проще закрепить ритм. Готовые варианты есть в библиотеке шаблонов.',
            null,
            'welcome'
        );

        Session::login($userId);
        $users->markLogin($userId);

        return Response::created($this->session($userId), 'Аккаунт создан');
    }

    /** POST /api/auth/login */
    public function login(Request $request): Response
    {
        $data = $this->validate($request, [
            'email'    => 'required|email|max:190',
            'password' => 'required|string|max:255',
        ]);

        $attempts = new LoginAttempt();
        $max = (int) Config::get('app.rate_limit.login_max_attempts');
        $decay = (int) Config::get('app.rate_limit.login_decay_minutes');

        // Ограничение частоты: по паре IP + email и общее по IP
        if ($attempts->recentFailures($request->ip, $data['email'], $decay) >= $max
            || $attempts->recentFailuresByIp($request->ip, $decay) >= $max * 4) {
            $retry = $attempts->secondsUntilUnlock($request->ip, $data['email'], $decay);
            throw new HttpException(
                429,
                'TOO_MANY_ATTEMPTS',
                'Слишком много неудачных попыток. Повторите через ' . (int) ceil($retry / 60) . ' мин.',
                ['retry_after' => $retry],
                ['Retry-After' => (string) $retry]
            );
        }

        $users = new User();
        $user = $users->findByEmailForAuth($data['email']);

        // Даже если пользователя нет, выполняем password_verify — одинаковое время ответа
        // не позволяет выяснить, зарегистрирован ли email.
        $hash = $user['password_hash'] ?? '$2y$10$Ivu2ULRT.oAwC1WecM0bM.25/4hAR486k5QrXvV61O3OOJHptEwji';
        $valid = password_verify($data['password'], $hash) && $user !== null;

        if (!$valid) {
            $attempts->record($request->ip, $data['email'], 'login', false);
            throw new HttpException(401, 'INVALID_CREDENTIALS', 'Неверный email или пароль');
        }

        if ($user['status'] === 'blocked') {
            throw new HttpException(403, 'ACCOUNT_BLOCKED', 'Аккаунт заблокирован администратором');
        }

        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            $users->updatePassword((int) $user['id'], $data['password']);
        }

        $attempts->clearFailures($request->ip, $data['email']);
        $attempts->record($request->ip, $data['email'], 'login', true);

        $userId = (int) $user['id'];
        Session::login($userId);
        $users->markLogin($userId);

        // Досчитываем достижения и бонусы, которые могли накопиться (например, после импорта данных)
        $settings = $users->findWithSettings($userId);
        (new GamificationService())->sync($userId, $settings['timezone']);

        return Response::json($this->session($userId), 200, 'Вы вошли в аккаунт');
    }

    /** POST /api/auth/logout */
    public function logout(Request $request): Response
    {
        Session::destroy();
        return Response::json(null, 200, 'Вы вышли из аккаунта');
    }

    /** GET /api/auth/me */
    public function me(Request $request): Response
    {
        return Response::json($this->session($request->userId()));
    }

    /** Данные текущей сессии: пользователь, уровень, CSRF-токен, счётчик уведомлений. */
    private function session(int $userId): array
    {
        $user = (new User())->findWithSettings($userId);

        return [
            'user'                 => User::present($user),
            'level'                => GamificationService::levelInfo((int) $user['xp']),
            'unread_notifications' => (new Notification())->unreadCount($userId),
            'csrf_token'           => Session::csrfToken(),
        ];
    }
}

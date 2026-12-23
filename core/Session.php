<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Безопасная серверная сессия.
 *  - cookie HttpOnly (недоступна из JavaScript → защита от кражи через XSS);
 *  - SameSite=Lax + проверка CSRF-токена для изменяющих запросов;
 *  - strict mode: PHP не принимает неизвестные идентификаторы сессий;
 *  - смена идентификатора при входе (защита от фиксации сессии).
 */
final class Session
{
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $config = Config::get('app.session');
        $lifetime = (int) $config['lifetime'] * 60;

        if (!is_dir($config['path'])) {
            mkdir($config['path'], 0770, true);
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.gc_maxlifetime', (string) $lifetime);
        session_save_path($config['path']);
        session_name($config['name']);
        session_set_cookie_params([
            'lifetime' => $lifetime,
            'path'     => '/',
            'secure'   => (bool) $config['secure'],
            'httponly' => true,
            'samesite' => $config['samesite'],
        ]);

        session_start();

        // Скользящее продление: обновляем cookie, пока пользователь активен
        if (isset($_SESSION['user_id']) && (time() - ($_SESSION['touched_at'] ?? 0)) > 3600) {
            $_SESSION['touched_at'] = time();
            setcookie(session_name(), session_id(), [
                'expires'  => time() + $lifetime,
                'path'     => '/',
                'secure'   => (bool) $config['secure'],
                'httponly' => true,
                'samesite' => $config['samesite'],
            ]);
        }
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public static function put(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    public static function login(int $userId): void
    {
        session_regenerate_id(true);
        $_SESSION['user_id'] = $userId;
        $_SESSION['touched_at'] = time();
        // Новый CSRF-токен после входа
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    public static function destroy(): void
    {
        $_SESSION = [];
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $params['path'],
            'secure'   => $params['secure'],
            'httponly' => true,
            'samesite' => $params['samesite'],
        ]);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    public static function csrfToken(): string
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }
}

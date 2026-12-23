<?php

declare(strict_types=1);

/**
 * Точка инициализации приложения: автозагрузка классов, загрузка .env,
 * часовой пояс и глобальная обработка ошибок.
 * Подключается фронт-контроллером (public/index.php) и cron-скриптами.
 */

define('BASE_PATH', __DIR__);

// PSR-4-подобная автозагрузка: пространство имён → каталог.
spl_autoload_register(static function (string $class): void {
    $map = [
        'App\\Core\\'        => BASE_PATH . '/core/',
        'App\\Controllers\\' => BASE_PATH . '/controllers/',
        'App\\Models\\'      => BASE_PATH . '/models/',
        'App\\Services\\'    => BASE_PATH . '/services/',
        'App\\Middleware\\'  => BASE_PATH . '/middleware/',
    ];

    foreach ($map as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
            $file = $dir . $relative . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
    }
});

App\Core\Env::load(BASE_PATH . '/.env');

date_default_timezone_set(App\Core\Env::get('APP_TIMEZONE', 'UTC'));

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', BASE_PATH . '/storage/logs/php-error.log');

// Любое предупреждение PHP превращаем в исключение — так ошибки не теряются.
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

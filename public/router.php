<?php

/**
 * Роутер для встроенного сервера PHP (локальная разработка без Apache/Nginx):
 *   php -S localhost:8000 -t public public/router.php
 * Статические файлы (аватары) отдаются напрямую, остальное — в index.php.
 */
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$file = __DIR__ . $path;

if ($path !== '/' && str_starts_with($path, '/uploads/') && is_file($file)) {
    return false;
}

require __DIR__ . '/index.php';

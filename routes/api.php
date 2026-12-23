<?php

declare(strict_types=1);

use App\Controllers\AchievementController;
use App\Controllers\Admin;
use App\Controllers\AuthController;
use App\Controllers\CalendarController;
use App\Controllers\CategoryController;
use App\Controllers\HabitController;
use App\Controllers\HabitLogController;
use App\Controllers\HealthController;
use App\Controllers\NotificationController;
use App\Controllers\ProfileController;
use App\Controllers\StatisticsController;
use App\Controllers\TemplateController;
use App\Core\Router;
use App\Middleware\AdminMiddleware;
use App\Middleware\AuthMiddleware;
use App\Middleware\CsrfMiddleware;

/**
 * Таблица маршрутов REST API.
 * CsrfMiddleware стоит на всех маршрутах: он пропускает безопасные методы (GET)
 * и проверяет токен для изменяющих запросов.
 */
return static function (Router $router): void {
    $router->group('/api', [CsrfMiddleware::class], static function (Router $r): void {

        $r->get('/health', [HealthController::class, 'index']);

        // ---------------------------------------------------------- Авторизация
        $r->get('/auth/csrf', [AuthController::class, 'csrf']);
        $r->post('/auth/register', [AuthController::class, 'register']);
        $r->post('/auth/login', [AuthController::class, 'login']);
        $r->post('/auth/logout', [AuthController::class, 'logout']);
        $r->get('/auth/me', [AuthController::class, 'me'], [AuthMiddleware::class]);

        // ---------------------------------------------------------- Защищённые разделы
        $r->group('', [AuthMiddleware::class], static function (Router $r): void {
            // Привычки
            $r->get('/habits', [HabitController::class, 'index']);
            $r->post('/habits', [HabitController::class, 'store']);
            $r->get('/habits/{id}', [HabitController::class, 'show']);
            $r->put('/habits/{id}', [HabitController::class, 'update']);
            $r->delete('/habits/{id}', [HabitController::class, 'destroy']);
            $r->post('/habits/{id}/archive', [HabitController::class, 'archive']);
            $r->post('/habits/{id}/restore', [HabitController::class, 'restore']);

            // Отметки выполнения
            $r->get('/habits/{id}/logs', [HabitLogController::class, 'index']);
            $r->post('/habits/{id}/logs', [HabitLogController::class, 'store']);
            $r->put('/habits/{id}/logs/{date}', [HabitLogController::class, 'update']);
            $r->delete('/habits/{id}/logs/{date}', [HabitLogController::class, 'destroy']);

            // Категории
            $r->get('/categories', [CategoryController::class, 'index']);
            $r->post('/categories', [CategoryController::class, 'store']);
            $r->put('/categories/{id}', [CategoryController::class, 'update']);
            $r->delete('/categories/{id}', [CategoryController::class, 'destroy']);

            // Статистика
            $r->get('/statistics/overview', [StatisticsController::class, 'overview']);
            $r->get('/statistics/daily', [StatisticsController::class, 'daily']);
            $r->get('/statistics/heatmap', [StatisticsController::class, 'heatmap']);
            $r->get('/statistics/report', [StatisticsController::class, 'report']);

            // Календарь
            $r->get('/calendar', [CalendarController::class, 'index']);
            $r->get('/calendar/day', [CalendarController::class, 'day']);

            // Достижения и опыт
            $r->get('/achievements', [AchievementController::class, 'index']);
            $r->get('/achievements/recent', [AchievementController::class, 'recent']);
            $r->get('/achievements/xp', [AchievementController::class, 'xp']);

            // Шаблоны
            $r->get('/templates', [TemplateController::class, 'index']);
            $r->get('/templates/{id}', [TemplateController::class, 'show']);

            // Уведомления
            $r->get('/notifications', [NotificationController::class, 'index']);
            $r->get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
            $r->put('/notifications/read-all', [NotificationController::class, 'markAllRead']);
            $r->put('/notifications/{id}/read', [NotificationController::class, 'markRead']);
            $r->delete('/notifications/{id}', [NotificationController::class, 'destroy']);

            // Профиль
            $r->get('/profile', [ProfileController::class, 'show']);
            $r->put('/profile', [ProfileController::class, 'update']);
            $r->put('/profile/password', [ProfileController::class, 'password']);
            $r->put('/profile/settings', [ProfileController::class, 'settings']);
            $r->post('/profile/avatar', [ProfileController::class, 'uploadAvatar']);
            $r->delete('/profile/avatar', [ProfileController::class, 'deleteAvatar']);

            // ------------------------------------------------------ Администрирование
            $r->group('/admin', [AdminMiddleware::class], static function (Router $r): void {
                $r->get('/dashboard', [Admin\DashboardController::class, 'index']);
                $r->get('/analytics', [Admin\DashboardController::class, 'analytics']);

                $r->get('/users', [Admin\UserController::class, 'index']);
                $r->get('/users/{id}', [Admin\UserController::class, 'show']);
                $r->put('/users/{id}/status', [Admin\UserController::class, 'status']);
                $r->put('/users/{id}/role', [Admin\UserController::class, 'role']);

                $r->get('/categories', [Admin\CategoryController::class, 'index']);
                $r->post('/categories', [Admin\CategoryController::class, 'store']);
                $r->put('/categories/{id}', [Admin\CategoryController::class, 'update']);
                $r->delete('/categories/{id}', [Admin\CategoryController::class, 'destroy']);

                $r->get('/templates', [Admin\TemplateController::class, 'index']);
                $r->post('/templates', [Admin\TemplateController::class, 'store']);
                $r->put('/templates/{id}', [Admin\TemplateController::class, 'update']);
                $r->delete('/templates/{id}', [Admin\TemplateController::class, 'destroy']);

                $r->get('/achievements', [Admin\AchievementController::class, 'index']);
                $r->post('/achievements', [Admin\AchievementController::class, 'store']);
                $r->put('/achievements/{id}', [Admin\AchievementController::class, 'update']);
                $r->delete('/achievements/{id}', [Admin\AchievementController::class, 'destroy']);
            });
        });
    });
};

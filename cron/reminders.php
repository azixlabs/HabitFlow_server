<?php

declare(strict_types=1);

/**
 * Формирование напоминаний о невыполненных привычках.
 *
 * Запуск каждые 5 минут через cron:
 *   *\/5 * * * * php /path/to/habitflow/backend/cron/reminders.php >> /var/log/habitflow-cron.log 2>&1
 *
 * Windows (Планировщик заданий): действие «php.exe C:\habitflow\backend\cron\reminders.php»,
 * триггер — повторять каждые 5 минут.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require dirname(__DIR__) . '/bootstrap.php';

$result = (new App\Services\ReminderService())->sendDueReminders();
printf("[%s] reminders: sent=%d skipped=%d\n", gmdate('Y-m-d H:i:s'), $result['sent'], $result['skipped']);

<?php

declare(strict_types=1);

/**
 * Еженедельные итоги. Скрипт можно запускать каждый час: сводка создаётся
 * только в понедельник по местному времени пользователя и только один раз
 * (ключ дедупликации weekly:{ГГГГНН}).
 *
 *   0 * * * * php /path/to/habitflow/backend/cron/weekly_summary.php >> /var/log/habitflow-cron.log 2>&1
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require dirname(__DIR__) . '/bootstrap.php';

$result = (new App\Services\ReminderService())->sendWeeklySummaries();
printf("[%s] weekly summaries: created=%d\n", gmdate('Y-m-d H:i:s'), $result['created']);

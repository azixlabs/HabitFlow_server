<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Models\Notification;
use App\Models\Reminder;

/**
 * Формирование напоминаний и еженедельных итогов. Запускается из cron-скриптов
 * (backend/cron/*.php), а не из HTTP-запросов.
 */
final class ReminderService
{
    /** Окно отправки: если cron был недоступен, напоминание старше 2 часов уже не отправляем. */
    private const WINDOW_MINUTES = 120;

    /**
     * Создаёт уведомления-напоминания для невыполненных привычек.
     * Условия: локальное время пользователя ≥ времени напоминания (в пределах окна),
     * сегодня напоминание ещё не отправлялось, привычка запланирована на сегодня и не выполнена.
     */
    public function sendDueReminders(?\DateTimeImmutable $nowUtc = null): array
    {
        $nowUtc ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $reminders = new Reminder();
        $notifications = new Notification();
        $progress = new ProgressService();
        $sent = 0;
        $skipped = 0;

        foreach ($reminders->dueCandidates() as $r) {
            $local = $nowUtc->setTimezone(new \DateTimeZone($r['timezone']));
            $today = $local->format('Y-m-d');

            if ($r['last_sent_date'] === $today) {
                continue;
            }

            $remindAt = new \DateTimeImmutable($today . ' ' . $r['remind_time'], new \DateTimeZone($r['timezone']));
            $diffMinutes = ($local->getTimestamp() - $remindAt->getTimestamp()) / 60;
            if ($diffMinutes < 0 || $diffMinutes > self::WINDOW_MINUTES) {
                continue;
            }

            $day = $progress->build((int) $r['user_id'], $today, $today, $today, $r['timezone']);
            $entry = $day['days'][$today]['entries'][(int) $r['habit_id']] ?? null;

            // Не запланирована сегодня или уже выполнена — напоминание не нужно
            if ($entry === null || $entry['completed']) {
                $reminders->markSent((int) $r['id'], $today);
                $skipped++;
                continue;
            }

            $body = $entry['flexible']
                ? sprintf('На этой неделе выполнено %d из %d.', $entry['week_done'], $entry['week_target'])
                : ($entry['progress'] > 0
                    ? sprintf('Выполнено на %d%%. Осталось совсем немного.', (int) round($entry['progress'] * 100))
                    : 'Сегодня ещё не отмечено.');

            $created = $notifications->create(
                (int) $r['user_id'],
                'reminder',
                'Пора: «' . $r['habit_name'] . '»',
                'Напоминание на ' . substr($r['remind_time'], 0, 5) . '. ' . $body,
                ['habit_id' => (int) $r['habit_id'], 'date' => $today],
                "reminder:{$r['habit_id']}:{$today}"
            );
            $reminders->markSent((int) $r['id'], $today);
            $created ? $sent++ : $skipped++;
        }

        return ['sent' => $sent, 'skipped' => $skipped];
    }

    /**
     * Еженедельные итоги: в понедельник (по местному времени пользователя)
     * создаётся сводка за прошедшую неделю. Ключ weekly:{ГГГГНН} исключает дубли.
     */
    public function sendWeeklySummaries(?\DateTimeImmutable $nowUtc = null): array
    {
        $nowUtc ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $notifications = new Notification();
        $progress = new ProgressService();
        $created = 0;

        $rows = Database::pdo()->query(
            "SELECT u.id, s.timezone FROM users u
             JOIN user_settings s ON s.user_id = u.id
             WHERE u.status = 'active' AND s.notify_weekly_summary = 1"
        )->fetchAll();

        foreach ($rows as $row) {
            $local = $nowUtc->setTimezone(new \DateTimeZone($row['timezone']));
            if ($local->format('N') !== '1') {
                continue; // только по понедельникам
            }

            $today = $local->format('Y-m-d');
            $from = Clock::addDays(Clock::mondayOf($today), -7);
            $to = Clock::addDays($from, 6);
            $matrix = $progress->build((int) $row['id'], $from, $to, $today, $row['timezone']);

            $required = 0;
            $completed = 0;
            $perfect = 0;
            $perHabit = [];
            foreach ($matrix['days'] as $day) {
                $required += $day['required'];
                $completed += $day['completed'];
                $perfect += (int) $day['perfect'];
                foreach ($day['entries'] as $id => $e) {
                    if ($e['required']) {
                        $perHabit[$id]['r'] = ($perHabit[$id]['r'] ?? 0) + 1;
                        $perHabit[$id]['c'] = ($perHabit[$id]['c'] ?? 0) + (int) $e['completed'];
                    }
                }
            }
            if ($required === 0) {
                continue;
            }

            uasort($perHabit, fn ($a, $b) => ($b['c'] / $b['r']) <=> ($a['c'] / $a['r']));
            $bestId = array_key_first($perHabit);
            $rate = (int) round($completed / $required * 100);

            $body = "Выполнено {$completed} из {$required} запланированных отметок ({$rate}%).";
            if ($perfect > 0) {
                $body .= " Идеальных дней: {$perfect}.";
            }
            if ($bestId !== null) {
                $body .= ' Самая стабильная привычка — «' . $matrix['habits'][$bestId]['name'] . '».';
            }

            $week = (new \DateTimeImmutable($from))->format('oW');
            if ($notifications->create((int) $row['id'], 'weekly_summary', 'Итоги прошлой недели', $body,
                ['from' => $from, 'to' => $to, 'rate' => $rate], "weekly:{$week}")) {
                $created++;
            }
        }

        return ['created' => $created];
    }
}

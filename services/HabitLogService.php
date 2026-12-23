<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Models\Habit;
use App\Models\HabitLog;

/**
 * Отметки выполнения.
 *
 * Режимы для количественных привычек и привычек по времени:
 *   set       — установить значение (например, 1.5 л);
 *   increment — прибавить к текущему (частичное выполнение: «+0.25 л», «+10 мин»).
 * Привычка считается выполненной, когда value ≥ target_value.
 * Значение 0 удаляет запись.
 */
final class HabitLogService
{
    private HabitLog $logs;

    public function __construct()
    {
        $this->logs = new HabitLog();
    }

    /** Проверяет, можно ли отмечать привычку в эту дату. */
    public function assertLoggable(array $habit, string $date, string $today): void
    {
        if ($habit['status'] !== 'active') {
            throw HttpException::conflict('Привычка находится в архиве. Восстановите её, чтобы делать отметки.', 'HABIT_ARCHIVED');
        }
        if ($date > $today) {
            throw HttpException::unprocessable('Нельзя отметить выполнение в будущем', ['date' => ['Дата: не может быть в будущем']]);
        }
        if ($date < $habit['start_date']) {
            throw HttpException::unprocessable('Дата раньше начала привычки', ['date' => ['Дата: раньше даты начала привычки']]);
        }
        if ($habit['end_date'] !== null && $date > $habit['end_date']) {
            throw HttpException::unprocessable('Привычка уже завершена', ['date' => ['Дата: позже даты окончания привычки']]);
        }
        if (!ScheduleService::isPlannedOn($habit, $date)) {
            throw HttpException::unprocessable('В этот день привычка не запланирована', ['date' => ['Дата: день не входит в расписание']]);
        }
    }

    /**
     * Сохраняет отметку и запускает пересчёт геймификации.
     * Блокировка строки (SELECT … FOR UPDATE) исключает гонку при двойном клике.
     */
    public function save(array $user, array $habitRow, string $date, ?float $value, string $mode, ?string $note): array
    {
        $timezone = $user['timezone'];
        $today = Clock::today($timezone);
        $habit = ScheduleService::prepare(Habit::normalize($habitRow), $timezone);
        $this->assertLoggable($habit, $date, $today);

        return Database::transaction(function () use ($user, $habit, $date, $value, $mode, $note, $today, $timezone) {
            $stmt = Database::pdo()->prepare('SELECT * FROM habit_logs WHERE habit_id = :h AND log_date = :d FOR UPDATE');
            $stmt->execute([':h' => $habit['id'], ':d' => $date]);
            $existing = $stmt->fetch() ?: null;

            $wasCompleted = $existing !== null && (bool) $existing['is_completed'];
            $current = $existing !== null ? (float) $existing['value'] : 0.0;
            $target = $habit['target_value'];

            if ($habit['habit_type'] === 'check') {
                $newValue = $value === null ? 1.0 : ($value > 0 ? 1.0 : 0.0);
            } elseif ($mode === 'increment') {
                $newValue = max(0.0, $current + (float) $value);
            } else {
                $newValue = max(0.0, (float) ($value ?? $target));
            }
            $newValue = round(min($newValue, 1000000), 2);
            $isCompleted = $newValue >= $target;

            if ($newValue <= 0 && ($note === null || $note === '')) {
                $this->logs->delete($habit['id'], $date);
                $log = null;
            } else {
                $this->logs->upsert($habit['id'], (int) $user['id'], $date, $newValue, $isCompleted, $note);
                $log = $this->logs->find($habit['id'], $date);
            }

            $rewards = (new GamificationService())->onLogChanged((int) $user['id'], $habit, $date, $wasCompleted, $isCompleted, $today, $timezone);

            return $this->result($habit, $date, $log, $rewards, (int) $user['id'], $today, $timezone);
        });
    }

    public function remove(array $user, array $habitRow, string $date): array
    {
        $timezone = $user['timezone'];
        $today = Clock::today($timezone);
        $habit = ScheduleService::prepare(Habit::normalize($habitRow), $timezone);

        if ($habit['status'] !== 'active') {
            throw HttpException::conflict('Привычка находится в архиве', 'HABIT_ARCHIVED');
        }

        return Database::transaction(function () use ($user, $habit, $date, $today, $timezone) {
            $existing = $this->logs->find($habit['id'], $date);
            if ($existing === null) {
                throw HttpException::notFound('Отметка за эту дату не найдена');
            }
            $this->logs->delete($habit['id'], $date);

            $rewards = (new GamificationService())->onLogChanged((int) $user['id'], $habit, $date, (bool) $existing['is_completed'], false, $today, $timezone);

            return $this->result($habit, $date, null, $rewards, (int) $user['id'], $today, $timezone);
        });
    }

    private function result(array $habit, string $date, ?array $log, array $rewards, int $userId, string $today, string $timezone): array
    {
        return [
            'habit_id' => $habit['id'],
            'date'     => $date,
            'log'      => $log ? HabitLog::present($log, $habit['target_value']) : null,
            'rewards'  => $rewards,
            'day'      => (new ProgressService())->daySummary($userId, $date, $today, $timezone),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Правила расписания привычки.
 *
 *  - daily          — привычка запланирована на каждый день;
 *  - weekdays       — только на выбранные дни недели (таблица habit_schedules);
 *  - times_per_week — гибкий график: N выполнений в любые дни недели (пн–вс).
 *
 * Привычка «в области действия» (in scope) в дату D, если:
 *   start_date ≤ D ≤ end_date (если задана) и D раньше даты архивации.
 */
final class ScheduleService
{
    /**
     * Добавляет к привычке служебное поле archived_date — дату архивации
     * в часовом поясе пользователя (archived_at в БД хранится в UTC).
     */
    public static function prepare(array $habit, string $timezone): array
    {
        $habit['archived_date'] = $habit['archived_at'] ? Clock::localDate($habit['archived_at'], $timezone) : null;
        return $habit;
    }

    public static function inScope(array $habit, string $date): bool
    {
        if ($date < $habit['start_date']) {
            return false;
        }
        if ($habit['end_date'] !== null && $date > $habit['end_date']) {
            return false;
        }
        if (($habit['archived_date'] ?? null) !== null && $date >= $habit['archived_date']) {
            return false;
        }
        return true;
    }

    /** Последний день, когда привычка действует (с учётом окончания и архивации). */
    public static function lastDay(array $habit, string $today): string
    {
        $last = $today;
        if ($habit['end_date'] !== null) {
            $last = min($last, $habit['end_date']);
        }
        if (($habit['archived_date'] ?? null) !== null) {
            $last = min($last, Clock::addDays($habit['archived_date'], -1));
        }
        return $last;
    }

    /**
     * Запланирована ли привычка с фиксированным расписанием на дату.
     * Для гибких привычок (times_per_week) любой день в области действия допустим.
     */
    public static function isPlannedOn(array $habit, string $date): bool
    {
        if (!self::inScope($habit, $date)) {
            return false;
        }
        return match ($habit['frequency_type']) {
            'daily'          => true,
            'weekdays'       => in_array(Clock::weekday($date), $habit['weekdays'], true),
            'times_per_week' => true,
            default          => false,
        };
    }

    public static function isFlexible(array $habit): bool
    {
        return $habit['frequency_type'] === 'times_per_week';
    }
}

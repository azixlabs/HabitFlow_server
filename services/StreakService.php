<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Подсчёт серий (streaks).
 *
 * 1) Серия активности пользователя — число дней подряд, в каждый из которых
 *    выполнена хотя бы одна привычка. Если сегодня ещё ничего не отмечено,
 *    серия не прерывается: отсчёт идёт со вчерашнего дня.
 *
 * 2) Серия привычки:
 *    • daily / weekdays — подряд выполненные ЗАПЛАНИРОВАННЫЕ дни
 *      (нерабочие дни для привычки «по будням» серию не прерывают);
 *    • times_per_week — подряд идущие недели, в которых выполнена норма N.
 *    Текущий день (или текущая неделя) серию не прерывает, пока он не закончился.
 */
final class StreakService
{
    /**
     * @param string[] $dates отсортированные по возрастанию даты с выполнениями
     * @return array{current: int, longest: int}
     */
    public static function activity(array $dates, string $today): array
    {
        $set = array_flip($dates);

        $current = 0;
        $cursor = isset($set[$today]) ? $today : Clock::addDays($today, -1);
        while (isset($set[$cursor])) {
            $current++;
            $cursor = Clock::addDays($cursor, -1);
        }

        $longest = 0;
        $run = 0;
        $prev = null;
        foreach ($dates as $date) {
            $run = ($prev !== null && Clock::addDays($prev, 1) === $date) ? $run + 1 : 1;
            $longest = max($longest, $run);
            $prev = $date;
        }

        return ['current' => $current, 'longest' => max($longest, $current)];
    }

    /**
     * @param array    $habit нормализованная привычка (ScheduleService::prepare)
     * @param string[] $completedDates даты выполнения этой привычки
     * @return array{current: int, best: int, unit: string}
     */
    public static function habit(array $habit, array $completedDates, string $today): array
    {
        $done = array_flip($completedDates);
        $last = ScheduleService::lastDay($habit, $today);

        if ($last < $habit['start_date']) {
            return ['current' => 0, 'best' => 0, 'unit' => ScheduleService::isFlexible($habit) ? 'weeks' : 'days'];
        }

        if (ScheduleService::isFlexible($habit)) {
            return self::weekly($habit, $done, $last, $today);
        }

        // Список запланированных дней от начала до последнего дня действия
        $planned = [];
        foreach (Clock::range($habit['start_date'], $last) as $date) {
            if (ScheduleService::isPlannedOn($habit, $date)) {
                $planned[] = $date;
            }
        }

        $best = 0;
        $run = 0;
        foreach ($planned as $date) {
            $run = isset($done[$date]) ? $run + 1 : 0;
            $best = max($best, $run);
        }

        $current = 0;
        for ($i = count($planned) - 1; $i >= 0; $i--) {
            $date = $planned[$i];
            if (isset($done[$date])) {
                $current++;
            } elseif ($date === $today) {
                continue; // сегодняшний день ещё не закончился
            } else {
                break;
            }
        }

        return ['current' => $current, 'best' => max($best, $current), 'unit' => 'days'];
    }

    private static function weekly(array $habit, array $done, string $last, string $today): array
    {
        $target = (int) $habit['times_per_week'];
        $weeks = [];
        for ($monday = Clock::mondayOf($habit['start_date']); $monday <= $last; $monday = Clock::addDays($monday, 7)) {
            $count = 0;
            foreach (Clock::range($monday, Clock::addDays($monday, 6)) as $date) {
                if (isset($done[$date])) {
                    $count++;
                }
            }
            $weeks[$monday] = $count >= $target;
        }

        $best = 0;
        $run = 0;
        foreach ($weeks as $ok) {
            $run = $ok ? $run + 1 : 0;
            $best = max($best, $run);
        }

        $currentWeek = Clock::mondayOf($today);
        $current = 0;
        foreach (array_reverse($weeks, true) as $monday => $ok) {
            if ($ok) {
                $current++;
            } elseif ($monday === $currentWeek) {
                continue; // текущая неделя ещё не закончилась
            } else {
                break;
            }
        }

        return ['current' => $current, 'best' => max($best, $current), 'unit' => 'weeks'];
    }
}

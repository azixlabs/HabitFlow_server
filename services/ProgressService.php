<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Habit;
use App\Models\HabitLog;

/**
 * «Матрица прогресса» — центральный алгоритм статистики.
 *
 * Для каждого дня периода и каждой привычки определяет:
 *   required  — входит ли привычка в план этого дня (знаменатель процента выполнения);
 *   completed — выполнена ли она (числитель).
 *
 * Правила для required:
 *   • daily / weekdays — привычка требуется в каждый запланированный день;
 *   • times_per_week (N раз в неделю) — «правило дедлайна»: в день D привычка
 *     требуется, если она в этот день выполнена ИЛИ если оставшихся дней недели
 *     уже не больше, чем недостающих выполнений (иначе норма будет сорвана).
 *     Благодаря этому за неделю требуется ровно max(N, фактических выполнений) отметок,
 *     а пропуски засчитываются только тогда, когда норму уже нельзя выполнить.
 *
 * На основе матрицы строятся дашборд, календарь, аналитика, «идеальные дни»
 * и еженедельные итоги — поэтому все разделы показывают согласованные цифры.
 */
final class ProgressService
{
    private Habit $habits;
    private HabitLog $logs;

    public function __construct()
    {
        $this->habits = new Habit();
        $this->logs = new HabitLog();
    }

    /**
     * @return array{habits: array<int, array>, days: array<string, array>}
     */
    public function build(int $userId, string $from, string $to, string $today, string $timezone, ?int $categoryId = null): array
    {
        $habits = [];
        foreach ($this->habits->inRange($userId, $from, $to, $categoryId) as $row) {
            $habit = ScheduleService::prepare(Habit::normalize($row), $timezone);
            $habits[$habit['id']] = $habit;
        }

        // Логи берём с понедельника первой недели — нужны для подсчёта недельной нормы
        $logIndex = [];
        foreach ($this->logs->forHabits(array_keys($habits), Clock::mondayOf($from), $to) as $log) {
            $logIndex[(int) $log['habit_id']][$log['log_date']] = $log;
        }

        $days = [];
        foreach (Clock::range($from, $to) as $date) {
            $isFuture = $date > $today;
            $entries = [];

            foreach ($habits as $id => $habit) {
                if (!ScheduleService::isPlannedOn($habit, $date)) {
                    continue;
                }
                $entries[$id] = $this->entry($habit, $date, $logIndex[$id] ?? [], $isFuture);
            }

            $required = 0;
            $completed = 0;
            foreach ($entries as $entry) {
                if ($entry['required']) {
                    $required++;
                    if ($entry['completed']) {
                        $completed++;
                    }
                }
            }

            $days[$date] = [
                'date'      => $date,
                'is_future' => $isFuture,
                'required'  => $required,
                'completed' => $completed,
                'rate'      => $required > 0 ? round($completed / $required, 4) : null,
                'perfect'   => !$isFuture && $required > 0 && $completed === $required,
                'entries'   => $entries,
            ];
        }

        return ['habits' => $habits, 'days' => $days];
    }

    private function entry(array $habit, string $date, array $logs, bool $isFuture): array
    {
        $log = $logs[$date] ?? null;
        $value = $log ? (float) $log['value'] : 0.0;
        $completed = $log !== null && (bool) $log['is_completed'];
        $target = $habit['target_value'];

        $entry = [
            'habit_id'  => $habit['id'],
            'completed' => $completed,
            'value'     => $value,
            'progress'  => $target > 0 ? min(1.0, round($value / $target, 4)) : 0.0,
            'note'      => $log['note'] ?? '',
            'flexible'  => false,
            'required'  => !$isFuture,
        ];

        if (ScheduleService::isFlexible($habit)) {
            $entry['flexible'] = true;
            $weekStart = max(Clock::mondayOf($date), $habit['start_date']);
            $weekEnd = Clock::sundayOf($date);

            $doneBefore = 0;
            $doneInWeek = 0;
            foreach (Clock::range($weekStart, $weekEnd) as $d) {
                if (isset($logs[$d]) && $logs[$d]['is_completed']) {
                    $doneInWeek++;
                    if ($d < $date) {
                        $doneBefore++;
                    }
                }
            }

            $daysLeft = 0;
            foreach (Clock::range($date, $weekEnd) as $d) {
                if (ScheduleService::inScope($habit, $d)) {
                    $daysLeft++;
                }
            }

            $needed = (int) $habit['times_per_week'] - $doneBefore;
            $entry['required'] = $completed || (!$isFuture && $needed > 0 && $needed >= $daysLeft);
            $entry['week_done'] = $doneInWeek;
            $entry['week_target'] = (int) $habit['times_per_week'];
        }

        return $entry;
    }

    /** Сводка одного дня (используется после каждой отметки). */
    public function daySummary(int $userId, string $date, string $today, string $timezone): array
    {
        $day = $this->build($userId, $date, $date, $today, $timezone)['days'][$date];
        unset($day['entries']);
        return $day;
    }
}

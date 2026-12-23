<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\HttpException;
use App\Models\Habit;
use App\Models\HabitLog;
use App\Models\XpTransaction;
use DateTimeImmutable;

/**
 * Аналитика пользователя. Все показатели строятся по реальным данным
 * из habit_logs через матрицу прогресса (ProgressService).
 */
final class StatisticsService
{
    private const MONTHS = ['январь', 'февраль', 'март', 'апрель', 'май', 'июнь', 'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь'];
    private const MONTHS_SHORT = ['янв', 'фев', 'мар', 'апр', 'май', 'июн', 'июл', 'авг', 'сен', 'окт', 'ноя', 'дек'];

    private ProgressService $progress;

    public function __construct(private readonly int $userId, private readonly string $timezone)
    {
        $this->progress = new ProgressService();
    }

    private function today(): string
    {
        return Clock::today($this->timezone);
    }

    /** Ключевые показатели для дашборда. */
    public function overview(): array
    {
        $today = $this->today();
        $logs = new HabitLog();
        $weekStart = Clock::mondayOf($today);
        $prevStart = Clock::addDays($weekStart, -7);

        $matrix = $this->progress->build($this->userId, $prevStart, $today, $today, $this->timezone);
        $todayDay = $matrix['days'][$today];

        $thisWeek = $this->totals(array_filter($matrix['days'], fn ($d) => $d['date'] >= $weekStart));
        $prevWeek = $this->totals(array_filter($matrix['days'], fn ($d) => $d['date'] < $weekStart && $d['date'] <= Clock::addDays($today, -7)));

        $streak = StreakService::activity($logs->activeDates($this->userId, $today), $today);
        $xp = (new XpTransaction())->total($this->userId);

        // Лучшая серия среди привычек
        $bestHabitStreak = 0;
        $completedByHabit = $logs->completedDatesByHabit($this->userId);
        foreach ((new Habit())->listForUser($this->userId, 'active') as $row) {
            $habit = ScheduleService::prepare(Habit::normalize($row), $this->timezone);
            if (!ScheduleService::isFlexible($habit)) {
                $bestHabitStreak = max($bestHabitStreak, StreakService::habit($habit, $completedByHabit[$habit['id']] ?? [], $today)['best']);
            }
        }

        return [
            'date'              => $today,
            'active_habits'     => (new Habit())->countForUser($this->userId, false),
            'today'             => [
                'required'  => $todayDay['required'],
                'completed' => $todayDay['completed'],
                'rate'      => $todayDay['rate'],
                'scheduled' => count($todayDay['entries']),
            ],
            'current_streak'    => $streak['current'],
            'longest_streak'    => $streak['longest'],
            'best_habit_streak' => $bestHabitStreak,
            'total_completions' => $logs->totalCompletions($this->userId),
            'perfect_days'      => (new XpTransaction())->countByType($this->userId, 'perfect_day'),
            'week'              => ['rate' => $thisWeek['rate'], 'previous_rate' => $prevWeek['rate'],
                                    'completed' => $thisWeek['completed'], 'required' => $thisWeek['required']],
            'level'             => GamificationService::levelInfo($xp),
        ];
    }

    /** Ряд по дням: сколько запланировано и выполнено. */
    public function daily(string $from, string $to): array
    {
        self::assertRange($from, $to, 366);
        $today = $this->today();
        $matrix = $this->progress->build($this->userId, $from, $to, $today, $this->timezone);

        return array_values(array_map(fn ($d) => [
            'date'      => $d['date'],
            'required'  => $d['required'],
            'completed' => $d['completed'],
            'rate'      => $d['is_future'] ? null : $d['rate'],
            'is_future' => $d['is_future'],
        ], $matrix['days']));
    }

    /** Тепловая карта: N полных недель, заканчивающихся текущей. */
    public function heatmap(int $weeks): array
    {
        $weeks = max(4, min(53, $weeks));
        $today = $this->today();
        $to = Clock::sundayOf($today);
        $from = Clock::addDays(Clock::mondayOf($today), -7 * ($weeks - 1));

        $matrix = $this->progress->build($this->userId, $from, $to, $today, $this->timezone);
        $days = [];
        foreach ($matrix['days'] as $d) {
            $rate = $d['is_future'] ? null : $d['rate'];
            $days[] = [
                'date'      => $d['date'],
                'completed' => $d['completed'],
                'required'  => $d['required'],
                'rate'      => $rate,
                'level'     => $this->heatLevel($d),
                'is_future' => $d['is_future'],
            ];
        }

        $activeDays = count(array_filter($days, fn ($d) => $d['completed'] > 0));
        return ['from' => $from, 'to' => $to, 'days' => $days, 'active_days' => $activeDays];
    }

    /** Уровень насыщенности ячейки тепловой карты 0–4. */
    private function heatLevel(array $day): int
    {
        if ($day['is_future'] || $day['completed'] === 0) {
            return 0;
        }
        $rate = $day['rate'] ?? 1.0;
        return match (true) {
            $rate >= 1.0  => 4,
            $rate >= 0.66 => 3,
            $rate >= 0.33 => 2,
            default       => 1,
        };
    }

    /**
     * Отчёт за период (week | month | year) со сравнением с предыдущим периодом,
     * статистикой по каждой привычке, категориям и дням недели.
     * $offset = 0 — текущий период, -1 — предыдущий и т.д.
     */
    public function report(string $period, int $offset): array
    {
        $today = $this->today();
        [$from, $to, $label] = $this->periodBounds($period, $offset, $today);
        [$prevFrom, $prevTo] = $this->periodBounds($period, $offset - 1, $today);

        if ($from > $today) {
            throw HttpException::unprocessable('Период ещё не наступил');
        }

        $matrix = $this->progress->build($this->userId, $from, $to, $today, $this->timezone);
        $prev = $this->progress->build($this->userId, $prevFrom, $prevTo, $today, $this->timezone);

        $days = array_filter($matrix['days'], fn ($d) => !$d['is_future']);
        $totals = $this->totals($days);
        $previousTotals = $this->totals($prev['days']);

        // Ряд для графика: дни (неделя/месяц) или месяцы (год)
        $series = [];
        if ($period === 'year') {
            foreach ($matrix['days'] as $d) {
                $m = (int) substr($d['date'], 5, 2);
                $series[$m] ??= ['key' => substr($d['date'], 0, 7), 'label' => self::MONTHS_SHORT[$m - 1], 'required' => 0, 'completed' => 0, 'is_future' => true];
                if (!$d['is_future']) {
                    $series[$m]['required'] += $d['required'];
                    $series[$m]['completed'] += $d['completed'];
                    $series[$m]['is_future'] = false;
                }
            }
            $series = array_values(array_map(function ($s) {
                $s['rate'] = $s['required'] > 0 ? round($s['completed'] / $s['required'], 4) : null;
                return $s;
            }, $series));
        } else {
            foreach ($matrix['days'] as $d) {
                $series[] = [
                    'key'       => $d['date'],
                    'label'     => $d['date'],
                    'required'  => $d['required'],
                    'completed' => $d['completed'],
                    'rate'      => $d['is_future'] ? null : $d['rate'],
                    'is_future' => $d['is_future'],
                ];
            }
        }

        return [
            'period'          => ['type' => $period, 'offset' => $offset, 'from' => $from, 'to' => $to, 'label' => $label],
            'previous_period' => ['from' => $prevFrom, 'to' => $prevTo],
            'totals'          => $totals,
            'previous_totals' => $previousTotals,
            'series'          => $series,
            'habits'          => $this->habitBreakdown($matrix, $days, $today),
            'categories'      => $this->categoryBreakdown($matrix, $days),
            'weekdays'        => $this->weekdayBreakdown($days),
        ];
    }

    private function totals(array $days): array
    {
        $required = 0;
        $completed = 0;
        $perfect = 0;
        $active = 0;
        foreach ($days as $d) {
            if ($d['is_future']) {
                continue;
            }
            $required += $d['required'];
            $completed += $d['completed'];
            $perfect += (int) $d['perfect'];
            $done = 0;
            foreach ($d['entries'] as $e) {
                $done += (int) $e['completed'];
            }
            $active += (int) ($done > 0);
        }
        return [
            'required'     => $required,
            'completed'    => $completed,
            'missed'       => $required - $completed,
            'rate'         => $required > 0 ? round($completed / $required, 4) : null,
            'perfect_days' => $perfect,
            'active_days'  => $active,
        ];
    }

    private function habitBreakdown(array $matrix, array $days, string $today): array
    {
        $stats = [];
        foreach ($days as $d) {
            foreach ($d['entries'] as $id => $e) {
                $stats[$id] ??= ['required' => 0, 'completed' => 0, 'value' => 0.0];
                $stats[$id]['value'] += $e['value'];
                if ($e['required']) {
                    $stats[$id]['required']++;
                    $stats[$id]['completed'] += (int) $e['completed'];
                }
            }
        }

        $completedByHabit = (new HabitLog())->completedDatesByHabit($this->userId);
        $result = [];
        foreach ($matrix['habits'] as $id => $habit) {
            $s = $stats[$id] ?? ['required' => 0, 'completed' => 0, 'value' => 0.0];
            $streak = StreakService::habit($habit, $completedByHabit[$id] ?? [], $today);
            $result[] = [
                'id'             => $id,
                'name'           => $habit['name'],
                'icon'           => $habit['icon'],
                'color'          => $habit['color'],
                'status'         => $habit['status'],
                'habit_type'     => $habit['habit_type'],
                'unit'           => $habit['unit'],
                'category'       => $habit['category_id'] ? ['id' => (int) $habit['category_id'], 'name' => $habit['category_name'], 'color' => $habit['category_color']] : null,
                'required'       => $s['required'],
                'completed'      => $s['completed'],
                'missed'         => $s['required'] - $s['completed'],
                'rate'           => $s['required'] > 0 ? round($s['completed'] / $s['required'], 4) : null,
                'total_value'    => round($s['value'], 2),
                'current_streak' => $streak['current'],
                'best_streak'    => $streak['best'],
                'streak_unit'    => $streak['unit'],
            ];
        }

        usort($result, fn ($a, $b) => ($b['rate'] ?? -1) <=> ($a['rate'] ?? -1));
        return $result;
    }

    private function categoryBreakdown(array $matrix, array $days): array
    {
        $result = [];
        foreach ($matrix['habits'] as $habit) {
            $key = $habit['category_id'] ? (int) $habit['category_id'] : 0;
            $result[$key] ??= [
                'id'           => $key ?: null,
                'name'         => $habit['category_name'] ?? 'Без категории',
                'color'        => $habit['category_color'] ?? '#8a8f98',
                'habits_count' => 0,
                'required'     => 0,
                'completed'    => 0,
            ];
            $result[$key]['habits_count']++;
        }
        foreach ($days as $d) {
            foreach ($d['entries'] as $id => $e) {
                $habit = $matrix['habits'][$id];
                $key = $habit['category_id'] ? (int) $habit['category_id'] : 0;
                if ($e['required']) {
                    $result[$key]['required']++;
                    $result[$key]['completed'] += (int) $e['completed'];
                }
            }
        }
        $result = array_values(array_map(function ($c) {
            $c['rate'] = $c['required'] > 0 ? round($c['completed'] / $c['required'], 4) : null;
            return $c;
        }, $result));
        usort($result, fn ($a, $b) => $b['completed'] <=> $a['completed']);
        return $result;
    }

    private function weekdayBreakdown(array $days): array
    {
        $names = ['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'];
        $acc = array_fill(1, 7, ['required' => 0, 'completed' => 0]);
        foreach ($days as $d) {
            $w = Clock::weekday($d['date']);
            $acc[$w]['required'] += $d['required'];
            $acc[$w]['completed'] += $d['completed'];
        }
        $result = [];
        foreach ($acc as $w => $a) {
            $result[] = [
                'weekday'   => $w,
                'label'     => $names[$w - 1],
                'required'  => $a['required'],
                'completed' => $a['completed'],
                'rate'      => $a['required'] > 0 ? round($a['completed'] / $a['required'], 4) : null,
            ];
        }
        return $result;
    }

    /** Границы периода: неделя (пн–вс), календарный месяц или год. */
    private function periodBounds(string $period, int $offset, string $today): array
    {
        $date = new DateTimeImmutable($today);

        switch ($period) {
            case 'week':
                $from = Clock::addDays(Clock::mondayOf($today), 7 * $offset);
                $to = Clock::addDays($from, 6);
                $label = $this->formatShort($from) . ' — ' . $this->formatShort($to);
                break;
            case 'month':
                $first = $date->modify('first day of this month')->modify(sprintf('%+d month', $offset));
                $from = $first->format('Y-m-d');
                $to = $first->modify('last day of this month')->format('Y-m-d');
                $label = self::MONTHS[(int) $first->format('n') - 1] . ' ' . $first->format('Y');
                break;
            case 'year':
                $year = (int) $date->format('Y') + $offset;
                $from = "{$year}-01-01";
                $to = "{$year}-12-31";
                $label = (string) $year;
                break;
            default:
                throw HttpException::unprocessable('Неизвестный период', ['period' => ['Допустимо: week, month, year']]);
        }

        return [$from, $to, $label];
    }

    private function formatShort(string $date): string
    {
        $d = new DateTimeImmutable($date);
        return $d->format('j') . ' ' . self::MONTHS_SHORT[(int) $d->format('n') - 1];
    }

    public static function assertRange(string $from, string $to, int $maxDays): void
    {
        if ($from > $to) {
            throw HttpException::unprocessable('Дата начала позже даты окончания');
        }
        if (Clock::diffDays($from, $to) >= $maxDays) {
            throw HttpException::unprocessable("Период не может превышать {$maxDays} дней");
        }
    }
}

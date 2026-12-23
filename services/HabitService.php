<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Validator;
use App\Models\Category;
use App\Models\Habit;
use App\Models\HabitLog;
use App\Models\Template;

/**
 * Бизнес-логика привычек: валидация, создание/изменение вместе с расписанием
 * и напоминанием (в одной транзакции), подготовка данных со статистикой.
 */
final class HabitService
{
    public const RULES = [
        'name'           => 'required|string|min:2|max:100',
        'description'    => 'nullable|string|max:500',
        'category_id'    => 'nullable|integer',
        'template_id'    => 'nullable|integer',
        'icon'           => 'required|icon',
        'color'          => 'required|color',
        'habit_type'     => 'required|in:check,quantity,duration',
        'target_value'   => 'nullable|numeric|min:0.01|max:1000000',
        'unit'           => 'nullable|string|max:24',
        'frequency_type' => 'required|in:daily,weekdays,times_per_week',
        'weekdays'       => 'nullable|weekdays',
        'times_per_week' => 'nullable|integer|min:1|max:7',
        'start_date'     => 'required|date',
        'end_date'       => 'nullable|date|after_or_equal:start_date',
        'reminder_time'  => 'nullable|time',
    ];

    private Habit $habits;

    public function __construct()
    {
        $this->habits = new Habit();
    }

    /** Проверяет и нормализует данные формы привычки. */
    public function validate(array $input, int $userId): array
    {
        $d = Validator::validate($input, self::RULES);
        $errors = [];

        $d['description'] ??= '';
        $d['unit'] ??= '';

        // Тип привычки определяет смысл целевого значения
        switch ($d['habit_type']) {
            case 'check':
                $d['target_value'] = 1;
                $d['unit'] = '';
                break;
            case 'duration':
                $d['unit'] = 'мин';
                if (empty($d['target_value'])) {
                    $errors['target_value'][] = 'Целевое значение: укажите длительность в минутах';
                } elseif ($d['target_value'] > 1440) {
                    $errors['target_value'][] = 'Целевое значение: не больше 1440 минут в день';
                }
                break;
            case 'quantity':
                if (empty($d['target_value'])) {
                    $errors['target_value'][] = 'Целевое значение: обязательно для количественной цели';
                }
                if ($d['unit'] === '') {
                    $errors['unit'][] = 'Единица измерения: обязательна для количественной цели';
                }
                break;
        }

        // Периодичность
        $d['weekdays'] ??= [];
        if ($d['frequency_type'] === 'weekdays') {
            if ($d['weekdays'] === []) {
                $errors['weekdays'][] = 'Дни недели: выберите хотя бы один день';
            }
            $d['times_per_week'] = null;
        } elseif ($d['frequency_type'] === 'times_per_week') {
            if (empty($d['times_per_week'])) {
                $errors['times_per_week'][] = 'Раз в неделю: укажите число от 1 до 7';
            }
            $d['weekdays'] = [];
        } else {
            $d['weekdays'] = [];
            $d['times_per_week'] = null;
        }

        if (!empty($d['category_id']) && !(new Category())->isAccessible((int) $d['category_id'], $userId)) {
            $errors['category_id'][] = 'Категория не найдена';
        }
        $d['category_id'] = !empty($d['category_id']) ? (int) $d['category_id'] : null;

        if (!empty($d['template_id']) && (new Template())->find((int) $d['template_id']) === null) {
            $d['template_id'] = null;
        }

        if ($errors !== []) {
            throw HttpException::unprocessable('Проверьте правильность заполнения полей', $errors);
        }

        return $d;
    }

    public function create(int $userId, array $data): int
    {
        return Database::transaction(function () use ($userId, $data) {
            $id = $this->habits->create($userId, $data);
            $this->habits->syncSchedule($id, $data['weekdays']);
            $this->habits->syncReminder($id, $userId, $data['reminder_time'] ?? null);
            if (!empty($data['template_id'])) {
                (new Template())->incrementUses((int) $data['template_id']);
            }
            return $id;
        });
    }

    public function update(int $habitId, int $userId, array $data): void
    {
        Database::transaction(function () use ($habitId, $userId, $data) {
            $this->habits->update($habitId, $data);
            $this->habits->syncSchedule($habitId, $data['weekdays']);
            $this->habits->syncReminder($habitId, $userId, $data['reminder_time'] ?? null);
        });
    }

    /** Возвращает привычку пользователя или 404 (проверка принадлежности). */
    public function findOrFail(int $habitId, int $userId): array
    {
        $habit = $this->habits->findForUser($habitId, $userId);
        if ($habit === null) {
            throw HttpException::notFound('Привычка не найдена');
        }
        return $habit;
    }

    /**
     * Привычки со статистикой: текущая и лучшая серии, всего выполнений,
     * процент выполнения за последние 30 дней.
     */
    public function presentWithStats(array $rows, int $userId, string $timezone): array
    {
        if ($rows === []) {
            return [];
        }
        $today = Clock::today($timezone);
        $completedByHabit = (new HabitLog())->completedDatesByHabit($userId);
        $matrix = (new ProgressService())->build($userId, Clock::addDays($today, -29), $today, $today, $timezone);

        $rate = [];
        foreach ($matrix['days'] as $day) {
            foreach ($day['entries'] as $habitId => $entry) {
                if ($entry['required']) {
                    $rate[$habitId]['required'] = ($rate[$habitId]['required'] ?? 0) + 1;
                    $rate[$habitId]['completed'] = ($rate[$habitId]['completed'] ?? 0) + (int) $entry['completed'];
                }
            }
        }

        $result = [];
        foreach ($rows as $row) {
            $habit = ScheduleService::prepare(Habit::normalize($row), $timezone);
            $dates = $completedByHabit[$habit['id']] ?? [];
            $streak = StreakService::habit($habit, $dates, $today);
            $r = $rate[$habit['id']] ?? ['required' => 0, 'completed' => 0];

            $result[] = Habit::present($habit) + [
                'stats' => [
                    'current_streak'    => $streak['current'],
                    'best_streak'       => $streak['best'],
                    'streak_unit'       => $streak['unit'],
                    'total_completions' => count($dates),
                    'rate_30d'          => $r['required'] > 0 ? round($r['completed'] / $r['required'], 4) : null,
                ],
            ];
        }
        return $result;
    }
}

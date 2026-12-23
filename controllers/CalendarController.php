<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Models\Habit;
use App\Services\Clock;
use App\Services\ProgressService;
use App\Services\StatisticsService;

final class CalendarController extends Controller
{
    /**
     * GET /api/calendar?from=&to=&category_id=
     * Сводка по дням для недельного/месячного вида (до 62 дней).
     */
    public function index(Request $request): Response
    {
        $timezone = $request->user['timezone'];
        $today = Clock::today($timezone);
        $q = $this->validateQuery($request, [
            'from'        => 'nullable|date',
            'to'          => 'nullable|date',
            'category_id' => 'nullable|integer',
        ]);
        $from = $q['from'] ?? Clock::mondayOf($today);
        $to = $q['to'] ?? Clock::sundayOf($today);
        StatisticsService::assertRange($from, $to, 62);

        $matrix = (new ProgressService())->build($request->userId(), $from, $to, $today, $timezone, $q['category_id'] ?? null);

        $days = [];
        foreach ($matrix['days'] as $day) {
            $habits = [];
            foreach ($day['entries'] as $id => $entry) {
                $habits[] = [
                    'id'        => $id,
                    'color'     => $matrix['habits'][$id]['color'],
                    'completed' => $entry['completed'],
                    'required'  => $entry['required'],
                    'progress'  => $entry['progress'],
                ];
            }
            $days[] = [
                'date'      => $day['date'],
                'is_today'  => $day['date'] === $today,
                'is_future' => $day['is_future'],
                'required'  => $day['required'],
                'completed' => $day['completed'],
                'rate'      => $day['rate'],
                'perfect'   => $day['perfect'],
                'habits'    => $habits,
            ];
        }

        return Response::json(['from' => $from, 'to' => $to, 'today' => $today, 'days' => $days]);
    }

    /**
     * GET /api/calendar/day?date=&category_id=
     * Полный список привычек дня с состоянием выполнения — для списка на дашборде
     * и боковой панели календаря.
     */
    public function day(Request $request): Response
    {
        $timezone = $request->user['timezone'];
        $today = Clock::today($timezone);
        $q = $this->validateQuery($request, ['date' => 'nullable|date', 'category_id' => 'nullable|integer']);
        $date = $q['date'] ?? $today;

        $matrix = (new ProgressService())->build($request->userId(), $date, $date, $today, $timezone, $q['category_id'] ?? null);
        $day = $matrix['days'][$date];

        $items = [];
        foreach ($day['entries'] as $id => $entry) {
            $habit = $matrix['habits'][$id];
            $items[] = [
                'habit'    => Habit::present($habit),
                'entry'    => $entry,
                'can_log'  => !$day['is_future'] && $habit['status'] === 'active',
            ];
        }

        // Сначала невыполненные обязательные, затем гибкие, затем выполненные
        usort($items, function ($a, $b) {
            $rank = fn ($i) => $i['entry']['completed'] ? 2 : ($i['entry']['required'] ? 0 : 1);
            return [$rank($a), $a['habit']['id']] <=> [$rank($b), $b['habit']['id']];
        });

        unset($day['entries']);
        $day['is_today'] = $date === $today;
        $day['can_log'] = $date <= $today;

        return Response::json(['day' => $day, 'items' => $items]);
    }
}

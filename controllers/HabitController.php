<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Models\Habit;
use App\Models\HabitLog;
use App\Services\Clock;
use App\Services\GamificationService;
use App\Services\HabitService;
use App\Services\ProgressService;

final class HabitController extends Controller
{
    private HabitService $service;
    private Habit $habits;

    public function __construct()
    {
        $this->service = new HabitService();
        $this->habits = new Habit();
    }

    /** GET /api/habits?status=active|archived|all&category_id= */
    public function index(Request $request): Response
    {
        $status = $request->query('status', 'active');
        $status = in_array($status, ['active', 'archived'], true) ? $status : null;
        $categoryId = ctype_digit((string) $request->query('category_id', '')) ? (int) $request->query('category_id') : null;

        $rows = $this->habits->listForUser($request->userId(), $status, $categoryId);
        return Response::json($this->service->presentWithStats($rows, $request->userId(), $request->user['timezone']));
    }

    /** POST /api/habits */
    public function store(Request $request): Response
    {
        $userId = $request->userId();
        $data = $this->service->validate($request->all(), $userId);
        $id = $this->service->create($userId, $data);

        $achievements = (new GamificationService())->onHabitCreated($userId);
        $habit = $this->service->presentWithStats([$this->habits->findForUser($id, $userId)], $userId, $request->user['timezone'])[0];

        return Response::created(['habit' => $habit, 'new_achievements' => $achievements], 'Привычка создана');
    }

    /** GET /api/habits/{id} — привычка, статистика и история за 12 недель. */
    public function show(Request $request): Response
    {
        $userId = $request->userId();
        $timezone = $request->user['timezone'];
        $row = $this->service->findOrFail($request->intParam('id'), $userId);
        $habit = $this->service->presentWithStats([$row], $userId, $timezone)[0];

        $today = Clock::today($timezone);
        $from = Clock::addDays(Clock::mondayOf($today), -7 * 11);
        $matrix = (new ProgressService())->build($userId, $from, Clock::sundayOf($today), $today, $timezone);

        $history = [];
        foreach ($matrix['days'] as $date => $day) {
            $entry = $day['entries'][$habit['id']] ?? null;
            $history[] = [
                'date'      => $date,
                'planned'   => $entry !== null,
                'required'  => $entry['required'] ?? false,
                'completed' => $entry['completed'] ?? false,
                'value'     => $entry['value'] ?? 0,
                'progress'  => $entry['progress'] ?? 0,
                'is_future' => $day['is_future'],
            ];
        }

        $logs = array_map(
            fn ($l) => HabitLog::present($l, $habit['target_value']),
            array_slice((new HabitLog())->forHabit($habit['id']), 0, 30)
        );

        return Response::json(['habit' => $habit, 'history' => $history, 'recent_logs' => $logs]);
    }

    /** PUT /api/habits/{id} */
    public function update(Request $request): Response
    {
        $userId = $request->userId();
        $existing = $this->service->findOrFail($request->intParam('id'), $userId);
        $data = $this->service->validate($request->all(), $userId);

        $this->service->update((int) $existing['id'], $userId, $data);
        $habit = $this->service->presentWithStats([$this->habits->findForUser((int) $existing['id'], $userId)], $userId, $request->user['timezone'])[0];

        return Response::json($habit, 200, 'Изменения сохранены');
    }

    /** POST /api/habits/{id}/archive */
    public function archive(Request $request): Response
    {
        return $this->changeStatus($request, 'archived', 'Привычка перенесена в архив');
    }

    /** POST /api/habits/{id}/restore */
    public function restore(Request $request): Response
    {
        return $this->changeStatus($request, 'active', 'Привычка восстановлена');
    }

    private function changeStatus(Request $request, string $status, string $message): Response
    {
        $userId = $request->userId();
        $habit = $this->service->findOrFail($request->intParam('id'), $userId);
        if ($habit['status'] === $status) {
            throw HttpException::conflict($status === 'archived' ? 'Привычка уже в архиве' : 'Привычка уже активна');
        }
        $this->habits->setStatus((int) $habit['id'], $status);
        $updated = $this->service->presentWithStats([$this->habits->findForUser((int) $habit['id'], $userId)], $userId, $request->user['timezone'])[0];

        return Response::json($updated, 200, $message);
    }

    /** DELETE /api/habits/{id} — удаление вместе с историей. */
    public function destroy(Request $request): Response
    {
        $userId = $request->userId();
        $habit = $this->service->findOrFail($request->intParam('id'), $userId);

        $this->habits->delete((int) $habit['id']);
        (new GamificationService())->onHabitDeleted($userId, (int) $habit['id']);

        return Response::json(null, 200, 'Привычка удалена');
    }
}

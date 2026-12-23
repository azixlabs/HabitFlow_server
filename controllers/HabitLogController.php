<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Models\HabitLog;
use App\Services\Clock;
use App\Services\HabitLogService;
use App\Services\HabitService;

final class HabitLogController extends Controller
{
    /** GET /api/habits/{id}/logs?from=&to= */
    public function index(Request $request): Response
    {
        $habit = (new HabitService())->findOrFail($request->intParam('id'), $request->userId());
        $q = $this->validateQuery($request, ['from' => 'nullable|date', 'to' => 'nullable|date']);

        $logs = (new HabitLog())->forHabit((int) $habit['id'], $q['from'] ?? null, $q['to'] ?? null);
        return Response::json(array_map(fn ($l) => HabitLog::present($l, (float) $habit['target_value']), $logs));
    }

    /**
     * POST /api/habits/{id}/logs
     * Тело: { date?: "YYYY-MM-DD" (по умолчанию сегодня), value?: число, mode?: "set"|"increment", note?: строка }
     */
    public function store(Request $request): Response
    {
        $habit = (new HabitService())->findOrFail($request->intParam('id'), $request->userId());
        $data = $this->validate($request, [
            'date'  => 'nullable|date',
            'value' => 'nullable|numeric|min:-1000000|max:1000000',
            'mode'  => 'nullable|in:set,increment',
            'note'  => 'nullable|string|max:500',
        ]);

        $date = $data['date'] ?? Clock::today($request->user['timezone']);
        $mode = $data['mode'] ?? 'set';
        if ($mode === 'set' && isset($data['value']) && $data['value'] < 0) {
            throw HttpException::unprocessable('Значение не может быть отрицательным', ['value' => ['Значение: не меньше 0']]);
        }

        $result = (new HabitLogService())->save($request->user, $habit, $date, $data['value'] ?? null, $mode, array_key_exists('note', $data) ? (string) $data['note'] : null);
        return Response::json($result, 200, 'Отметка сохранена');
    }

    /** PUT /api/habits/{id}/logs/{date} — установить значение за конкретную дату. */
    public function update(Request $request): Response
    {
        $habit = (new HabitService())->findOrFail($request->intParam('id'), $request->userId());
        $date = $this->dateParam($request);
        $data = $this->validate($request, [
            'value' => 'required|numeric|min:0|max:1000000',
            'note'  => 'nullable|string|max:500',
        ]);

        $result = (new HabitLogService())->save($request->user, $habit, $date, $data['value'], 'set', array_key_exists('note', $data) ? (string) $data['note'] : null);
        return Response::json($result, 200, 'Отметка обновлена');
    }

    /** DELETE /api/habits/{id}/logs/{date} — снять отметку. */
    public function destroy(Request $request): Response
    {
        $habit = (new HabitService())->findOrFail($request->intParam('id'), $request->userId());
        $result = (new HabitLogService())->remove($request->user, $habit, $this->dateParam($request));
        return Response::json($result, 200, 'Отметка снята');
    }

    private function dateParam(Request $request): string
    {
        return Validator::validate(['date' => $request->param('date')], ['date' => 'required|date'])['date'];
    }
}

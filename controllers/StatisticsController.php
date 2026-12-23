<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Services\Clock;
use App\Services\StatisticsService;

final class StatisticsController extends Controller
{
    private function service(Request $request): StatisticsService
    {
        return new StatisticsService($request->userId(), $request->user['timezone']);
    }

    /** GET /api/statistics/overview */
    public function overview(Request $request): Response
    {
        return Response::json($this->service($request)->overview());
    }

    /** GET /api/statistics/daily?from=&to= (по умолчанию — последние 30 дней) */
    public function daily(Request $request): Response
    {
        $today = Clock::today($request->user['timezone']);
        $q = $this->validateQuery($request, ['from' => 'nullable|date', 'to' => 'nullable|date']);
        $to = $q['to'] ?? $today;
        $from = $q['from'] ?? Clock::addDays($to, -29);

        return Response::json($this->service($request)->daily($from, $to));
    }

    /** GET /api/statistics/heatmap?weeks=26 */
    public function heatmap(Request $request): Response
    {
        $q = $this->validateQuery($request, ['weeks' => 'nullable|integer|min:4|max:53']);
        return Response::json($this->service($request)->heatmap($q['weeks'] ?? 26));
    }

    /** GET /api/statistics/report?period=week|month|year&offset=0 */
    public function report(Request $request): Response
    {
        $q = $this->validateQuery($request, [
            'period' => 'nullable|in:week,month,year',
            'offset' => 'nullable|integer|min:-520|max:0',
        ]);
        return Response::json($this->service($request)->report($q['period'] ?? 'week', $q['offset'] ?? 0));
    }
}

<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Services\AdminStatsService;

final class DashboardController extends Controller
{
    /** GET /api/admin/dashboard */
    public function index(Request $request): Response
    {
        $stats = new AdminStatsService();
        return Response::json([
            'summary'       => $stats->summary(),
            'series'        => $stats->series(30),
            'categories'    => array_slice($stats->categories(), 0, 6),
            'top_templates' => $stats->topTemplates(5),
        ]);
    }

    /** GET /api/admin/analytics?days=30|90|365 */
    public function analytics(Request $request): Response
    {
        $q = $this->validateQuery($request, ['days' => 'nullable|in:7,30,90,365']);
        $days = (int) ($q['days'] ?? 30);
        $stats = new AdminStatsService();

        return Response::json([
            'days'         => $days,
            'series'       => $stats->series($days),
            'categories'   => $stats->categories(),
            'distribution' => $stats->distribution(),
            'top_users'    => $stats->topUsers(5),
            'top_templates'=> $stats->topTemplates(8),
        ]);
    }
}

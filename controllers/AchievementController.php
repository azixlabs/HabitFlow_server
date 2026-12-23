<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Models\Achievement;
use App\Models\User;
use App\Models\XpTransaction;
use App\Services\Clock;
use App\Services\GamificationService;

final class AchievementController extends Controller
{
    /** GET /api/achievements — коллекция с прогрессом по каждому достижению. */
    public function index(Request $request): Response
    {
        $userId = $request->userId();
        $today = Clock::today($request->user['timezone']);
        $gamification = new GamificationService();
        $metrics = $gamification->metrics($userId, $today, (int) $request->user['level']);

        $items = array_map(function ($row) use ($metrics) {
            $a = Achievement::present($row);
            $current = (int) $metrics[$a['condition_type']];
            $a['current_value'] = min($current, $a['condition_value']);
            $a['progress'] = $a['unlocked'] ? 1.0 : round(min(1, $current / max(1, $a['condition_value'])), 4);
            return $a;
        }, (new Achievement())->forUser($userId));

        return Response::json([
            'items'    => $items,
            'unlocked' => count(array_filter($items, fn ($a) => $a['unlocked'])),
            'total'    => count($items),
            'level'    => GamificationService::levelInfo((int) $request->user['xp']),
            'metrics'  => $metrics,
        ]);
    }

    /** GET /api/achievements/recent?limit=4 */
    public function recent(Request $request): Response
    {
        $limit = max(1, min(20, (int) $request->query('limit', 4)));
        $rows = (new Achievement())->recentForUser($request->userId(), $limit);
        return Response::json(array_map([Achievement::class, 'present'], $rows));
    }

    /** GET /api/achievements/xp — уровень и история начислений опыта. */
    public function xp(Request $request): Response
    {
        $rows = (new XpTransaction())->recent($request->userId(), 30);
        return Response::json([
            'level'        => GamificationService::levelInfo((int) $request->user['xp']),
            'transactions' => array_map(fn ($t) => [
                'id'          => (int) $t['id'],
                'amount'      => (int) $t['amount'],
                'source_type' => $t['source_type'],
                'description' => $t['description'],
                'created_at'  => User::iso($t['created_at']),
            ], $rows),
        ]);
    }
}

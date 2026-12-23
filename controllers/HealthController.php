<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;

/** GET /api/health — проверка доступности API и базы данных. */
final class HealthController extends Controller
{
    public function index(Request $request): Response
    {
        Database::pdo()->query('SELECT 1');
        return Response::json(['status' => 'ok', 'time' => gmdate('c')]);
    }
}

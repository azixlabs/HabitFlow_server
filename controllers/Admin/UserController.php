<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Controller;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Models\Achievement;
use App\Models\Habit;
use App\Models\HabitLog;
use App\Models\User;

final class UserController extends Controller
{
    /** GET /api/admin/users?search=&status=&role=&page=&per_page= */
    public function index(Request $request): Response
    {
        [$page, $perPage, $offset] = $this->pagination($request, 15);
        $q = $this->validateQuery($request, [
            'search' => 'nullable|string|max:100',
            'status' => 'nullable|in:active,blocked',
            'role'   => 'nullable|in:user,admin',
        ]);

        [$rows, $total] = (new User())->paginate($q['search'] ?? null, $q['status'] ?? null, $q['role'] ?? null, $perPage, $offset);

        $items = array_map(fn ($r) => User::present($r) + [
            'level'             => (int) $r['level'],
            'xp'                => (int) $r['xp'],
            'habits_count'      => (int) $r['habits_count'],
            'completions_count' => (int) $r['completions_count'],
        ], $rows);

        return Response::json($items, 200, null, $this->paginationMeta($page, $perPage, $total));
    }

    /** GET /api/admin/users/{id} */
    public function show(Request $request): Response
    {
        $user = $this->findOrFail($request->intParam('id'));
        $id = (int) $user['id'];

        return Response::json(User::present($user) + [
            'level'        => (int) $user['level'],
            'xp'           => (int) $user['xp'],
            'last_login_at'=> User::iso($user['last_login_at']),
            'stats'        => [
                'habits_active'     => (new Habit())->countForUser($id, false),
                'habits_total'      => (new Habit())->countForUser($id),
                'completions'       => (new HabitLog())->totalCompletions($id),
                'achievements'      => (new Achievement())->countUnlocked($id),
            ],
        ]);
    }

    /** PUT /api/admin/users/{id}/status — блокировка / разблокировка. */
    public function status(Request $request): Response
    {
        $user = $this->findOrFail($request->intParam('id'));
        $data = $this->validate($request, ['status' => 'required|in:active,blocked']);

        if ((int) $user['id'] === $request->userId()) {
            throw HttpException::forbidden('Нельзя заблокировать собственную учётную запись');
        }
        if ($user['role'] === 'admin' && $data['status'] === 'blocked') {
            throw HttpException::forbidden('Сначала снимите с пользователя роль администратора');
        }

        (new User())->setStatus((int) $user['id'], $data['status']);
        return Response::json(
            User::present((new User())->findWithSettings((int) $user['id'])),
            200,
            $data['status'] === 'blocked' ? 'Пользователь заблокирован' : 'Пользователь разблокирован'
        );
    }

    /** PUT /api/admin/users/{id}/role */
    public function role(Request $request): Response
    {
        $user = $this->findOrFail($request->intParam('id'));
        $data = $this->validate($request, ['role' => 'required|in:user,admin']);

        if ((int) $user['id'] === $request->userId()) {
            throw HttpException::forbidden('Нельзя изменить собственную роль');
        }
        if ($user['status'] === 'blocked' && $data['role'] === 'admin') {
            throw HttpException::conflict('Заблокированному пользователю нельзя выдать роль администратора');
        }

        (new User())->setRole((int) $user['id'], $data['role']);
        return Response::json(User::present((new User())->findWithSettings((int) $user['id'])), 200, 'Роль изменена');
    }

    private function findOrFail(int $id): array
    {
        $user = (new User())->findWithSettings($id);
        if ($user === null) {
            throw HttpException::notFound('Пользователь не найден');
        }
        return $user;
    }
}

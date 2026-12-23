<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Controller;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Models\Achievement;

/** Управление системными достижениями. */
final class AchievementController extends Controller
{
    private const RULES = [
        'code'            => 'required|string|min:3|max:50',
        'title'           => 'required|string|min:2|max:100',
        'description'     => 'required|string|min:2|max:255',
        'icon'            => 'required|icon',
        'condition_type'  => 'required|in:total_completions,activity_streak,perfect_days,habits_created,level',
        'condition_value' => 'required|integer|min:1|max:100000',
        'xp_reward'       => 'required|integer|min:0|max:10000',
        'tier'            => 'required|in:bronze,silver,gold',
        'is_active'       => 'required|boolean',
        'sort_order'      => 'nullable|integer|min:0|max:1000',
    ];

    public function index(Request $request): Response
    {
        return Response::json(array_map([Achievement::class, 'present'], (new Achievement())->all()));
    }

    public function store(Request $request): Response
    {
        $model = new Achievement();
        $data = $this->clean($request, $model, 0);
        $id = $model->save(null, $data);
        return Response::created(Achievement::present($model->find($id)), 'Достижение создано');
    }

    public function update(Request $request): Response
    {
        $model = new Achievement();
        $achievement = $model->find($request->intParam('id')) ?? throw HttpException::notFound('Достижение не найдено');
        $data = $this->clean($request, $model, (int) $achievement['id']);
        $model->save((int) $achievement['id'], $data);
        return Response::json(Achievement::present($model->find((int) $achievement['id'])), 200, 'Достижение обновлено');
    }

    public function destroy(Request $request): Response
    {
        $model = new Achievement();
        $achievement = $model->find($request->intParam('id')) ?? throw HttpException::notFound('Достижение не найдено');
        $model->delete((int) $achievement['id']);
        return Response::json(null, 200, 'Достижение удалено');
    }

    private function clean(Request $request, Achievement $model, int $exceptId): array
    {
        $data = $this->validate($request, self::RULES);
        $data['code'] = strtolower(preg_replace('/[^a-z0-9_]+/i', '_', $data['code']) ?? '');
        if ($model->codeExists($data['code'], $exceptId)) {
            throw HttpException::unprocessable('Код уже используется', ['code' => ['Код: должен быть уникальным']]);
        }
        return $data;
    }
}

<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Controller;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Models\Category;
use App\Models\Template;

/** Управление библиотекой шаблонов привычек. */
final class TemplateController extends Controller
{
    private const RULES = [
        'name'           => 'required|string|min:2|max:100',
        'description'    => 'nullable|string|max:500',
        'category_id'    => 'nullable|integer',
        'icon'           => 'required|icon',
        'color'          => 'required|color',
        'habit_type'     => 'required|in:check,quantity,duration',
        'target_value'   => 'nullable|numeric|min:0.01|max:1000000',
        'unit'           => 'nullable|string|max:24',
        'frequency_type' => 'required|in:daily,weekdays,times_per_week',
        'weekdays'       => 'nullable|weekdays',
        'times_per_week' => 'nullable|integer|min:1|max:7',
        'difficulty'     => 'required|in:easy,medium,hard',
        'is_active'      => 'required|boolean',
    ];

    public function index(Request $request): Response
    {
        $rows = (new Template())->search($request->query('search'), null, null, false);
        return Response::json(array_map([Template::class, 'present'], $rows));
    }

    public function store(Request $request): Response
    {
        $model = new Template();
        $id = $model->save(null, $this->clean($request));
        return Response::created(Template::present($model->find($id, false)), 'Шаблон создан');
    }

    public function update(Request $request): Response
    {
        $model = new Template();
        $template = $model->find($request->intParam('id'), false) ?? throw HttpException::notFound('Шаблон не найден');
        $model->save((int) $template['id'], $this->clean($request));
        return Response::json(Template::present($model->find((int) $template['id'], false)), 200, 'Шаблон обновлён');
    }

    public function destroy(Request $request): Response
    {
        $model = new Template();
        $template = $model->find($request->intParam('id'), false) ?? throw HttpException::notFound('Шаблон не найден');
        $model->delete((int) $template['id']);
        return Response::json(null, 200, 'Шаблон удалён');
    }

    /** Валидация и согласование полей так же, как для привычек пользователя. */
    private function clean(Request $request): array
    {
        $d = $this->validate($request, self::RULES);
        $errors = [];
        $d['weekdays'] ??= [];
        $d['unit'] ??= '';

        if ($d['habit_type'] === 'check') {
            $d['target_value'] = 1;
            $d['unit'] = '';
        } elseif (empty($d['target_value'])) {
            $errors['target_value'][] = 'Целевое значение: обязательно для этого типа';
        }
        if ($d['habit_type'] === 'duration') {
            $d['unit'] = 'мин';
        }
        if ($d['habit_type'] === 'quantity' && $d['unit'] === '') {
            $errors['unit'][] = 'Единица измерения: обязательна';
        }
        if ($d['frequency_type'] === 'weekdays' && $d['weekdays'] === []) {
            $errors['weekdays'][] = 'Дни недели: выберите хотя бы один день';
        }
        if ($d['frequency_type'] === 'times_per_week' && empty($d['times_per_week'])) {
            $errors['times_per_week'][] = 'Раз в неделю: укажите число от 1 до 7';
        }
        if ($d['frequency_type'] !== 'weekdays') {
            $d['weekdays'] = [];
        }
        if ($d['frequency_type'] !== 'times_per_week') {
            $d['times_per_week'] = null;
        }
        if (!empty($d['category_id'])) {
            $category = (new Category())->find((int) $d['category_id']);
            if ($category === null || $category['user_id'] !== null) {
                $errors['category_id'][] = 'Категория не найдена';
            }
        }
        $d['category_id'] = !empty($d['category_id']) ? (int) $d['category_id'] : null;

        if ($errors !== []) {
            throw HttpException::unprocessable('Проверьте правильность заполнения полей', $errors);
        }
        return $d;
    }
}

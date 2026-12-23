<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Models\Category;

/**
 * Категории пользователя: системные доступны только для чтения,
 * собственные — полный CRUD.
 */
final class CategoryController extends Controller
{
    private const RULES = [
        'name'  => 'required|string|min:2|max:60',
        'icon'  => 'required|icon',
        'color' => 'required|color',
    ];

    /** GET /api/categories */
    public function index(Request $request): Response
    {
        $rows = (new Category())->forUser($request->userId());
        return Response::json(array_map([Category::class, 'present'], $rows));
    }

    /** POST /api/categories */
    public function store(Request $request): Response
    {
        $userId = $request->userId();
        $data = $this->validate($request, self::RULES);
        $categories = new Category();

        $data['slug'] = Category::slugify($data['name']);
        if ($categories->slugExists($data['slug'], $userId)) {
            throw HttpException::unprocessable('Категория с таким названием уже есть', ['name' => ['Название: такая категория уже существует']]);
        }

        $id = $categories->create($userId, $data);
        return Response::created(Category::present($categories->find($id)), 'Категория создана');
    }

    /** PUT /api/categories/{id} */
    public function update(Request $request): Response
    {
        $userId = $request->userId();
        $categories = new Category();
        $category = $this->ownOrFail($categories, $request->intParam('id'), $userId);
        $data = $this->validate($request, self::RULES);

        $data['slug'] = Category::slugify($data['name']);
        if ($categories->slugExists($data['slug'], $userId, (int) $category['id'])) {
            throw HttpException::unprocessable('Категория с таким названием уже есть', ['name' => ['Название: такая категория уже существует']]);
        }

        $categories->update((int) $category['id'], $data + ['sort_order' => (int) $category['sort_order']]);
        return Response::json(Category::present($categories->find((int) $category['id'])), 200, 'Категория обновлена');
    }

    /** DELETE /api/categories/{id} — привычки остаются, но без категории. */
    public function destroy(Request $request): Response
    {
        $categories = new Category();
        $category = $this->ownOrFail($categories, $request->intParam('id'), $request->userId());
        $categories->delete((int) $category['id']);
        return Response::json(null, 200, 'Категория удалена');
    }

    private function ownOrFail(Category $categories, int $id, int $userId): array
    {
        $category = $categories->find($id);
        if ($category === null) {
            throw HttpException::notFound('Категория не найдена');
        }
        if ($category['user_id'] === null) {
            throw HttpException::forbidden('Системные категории нельзя изменять');
        }
        if ((int) $category['user_id'] !== $userId) {
            throw HttpException::notFound('Категория не найдена');
        }
        return $category;
    }
}

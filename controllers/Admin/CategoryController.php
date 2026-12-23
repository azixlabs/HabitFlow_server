<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Controller;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Models\Category;

/** Управление системными категориями. */
final class CategoryController extends Controller
{
    private const RULES = [
        'name'       => 'required|string|min:2|max:60',
        'icon'       => 'required|icon',
        'color'      => 'required|color',
        'sort_order' => 'nullable|integer|min:0|max:1000',
    ];

    public function index(Request $request): Response
    {
        return Response::json(array_map([Category::class, 'present'], (new Category())->system()));
    }

    public function store(Request $request): Response
    {
        $data = $this->validate($request, self::RULES);
        $categories = new Category();
        $data['slug'] = Category::slugify($data['name']);

        if ($categories->slugExists($data['slug'], null)) {
            throw HttpException::unprocessable('Категория уже существует', ['name' => ['Название: такая категория уже есть']]);
        }
        $id = $categories->create(null, $data);
        return Response::created(Category::present($categories->find($id)), 'Категория создана');
    }

    public function update(Request $request): Response
    {
        $categories = new Category();
        $category = $this->findOrFail($categories, $request->intParam('id'));
        $data = $this->validate($request, self::RULES);
        $data['slug'] = Category::slugify($data['name']);

        if ($categories->slugExists($data['slug'], null, (int) $category['id'])) {
            throw HttpException::unprocessable('Категория уже существует', ['name' => ['Название: такая категория уже есть']]);
        }
        $categories->update((int) $category['id'], $data);
        return Response::json(Category::present($categories->find((int) $category['id'])), 200, 'Категория обновлена');
    }

    public function destroy(Request $request): Response
    {
        $categories = new Category();
        $category = $this->findOrFail($categories, $request->intParam('id'));
        $categories->delete((int) $category['id']);
        return Response::json(null, 200, 'Категория удалена. Связанные привычки остались без категории.');
    }

    private function findOrFail(Category $categories, int $id): array
    {
        $category = $categories->find($id);
        if ($category === null || $category['user_id'] !== null) {
            throw HttpException::notFound('Категория не найдена');
        }
        return $category;
    }
}

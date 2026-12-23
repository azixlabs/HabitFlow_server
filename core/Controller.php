<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Базовый контроллер с общими вспомогательными методами.
 */
abstract class Controller
{
    protected function validate(Request $request, array $rules): array
    {
        return Validator::validate($request->all(), $rules);
    }

    protected function validateQuery(Request $request, array $rules): array
    {
        return Validator::validate($request->query, $rules);
    }

    /** Параметры пагинации из query: ?page=1&per_page=20 */
    protected function pagination(Request $request, int $defaultPerPage = 20): array
    {
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(100, max(1, (int) $request->query('per_page', $defaultPerPage)));
        return [$page, $perPage, ($page - 1) * $perPage];
    }

    protected function paginationMeta(int $page, int $perPage, int $total): array
    {
        return [
            'page'      => $page,
            'per_page'  => $perPage,
            'total'     => $total,
            'last_page' => max(1, (int) ceil($total / $perPage)),
        ];
    }
}

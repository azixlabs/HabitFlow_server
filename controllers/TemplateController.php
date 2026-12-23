<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Models\Template;

final class TemplateController extends Controller
{
    /** GET /api/templates?search=&category_id=&type= */
    public function index(Request $request): Response
    {
        $q = $this->validateQuery($request, [
            'search'      => 'nullable|string|max:100',
            'category_id' => 'nullable|integer',
            'type'        => 'nullable|in:check,quantity,duration',
        ]);
        $rows = (new Template())->search($q['search'] ?? null, $q['category_id'] ?? null, $q['type'] ?? null);
        return Response::json(array_map([Template::class, 'present'], $rows));
    }

    /** GET /api/templates/{id} */
    public function show(Request $request): Response
    {
        $template = (new Template())->find($request->intParam('id'));
        if ($template === null) {
            throw HttpException::notFound('Шаблон не найден');
        }
        return Response::json(Template::present($template));
    }
}

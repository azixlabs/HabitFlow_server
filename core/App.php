<?php

declare(strict_types=1);

namespace App\Core;

use App\Middleware\CorsMiddleware;
use Throwable;

/**
 * Ядро приложения: принимает запрос, применяет CORS, вызывает маршрутизатор
 * и преобразует любые исключения в JSON-ответ единого формата.
 */
final class App
{
    public function run(): void
    {
        $cors = new CorsMiddleware();

        try {
            $request = Request::capture();

            $response = $cors->handle($request, function (Request $request): Response {
                Session::start();
                $router = new Router();
                (require BASE_PATH . '/routes/api.php')($router);
                return $router->dispatch($request);
            });
        } catch (HttpException $e) {
            $response = Response::error($e->status, $e->errorCode, $e->getMessage(), $e->details);
            foreach ($e->headers as $name => $value) {
                $response->withHeader($name, $value);
            }
            $cors->applyHeaders($response);
        } catch (Throwable $e) {
            error_log((string) $e);
            $message = Config::get('app.debug') ? $e->getMessage() : 'Внутренняя ошибка сервера';
            $response = Response::error(500, 'SERVER_ERROR', $message);
            $cors->applyHeaders($response);
        }

        $response->send();
    }
}

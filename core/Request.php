<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Обёртка над входящим HTTP-запросом.
 */
final class Request
{
    /** Параметры маршрута, например {id} */
    public array $params = [];

    /** Текущий авторизованный пользователь (заполняется AuthMiddleware) */
    public ?array $user = null;

    private array $body;

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        array $body,
        public readonly array $files,
        private readonly array $headers,
        public readonly string $ip,
    ) {
        $this->body = $body;
    }

    public static function capture(): self
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $path = '/' . trim($path, '/');

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }

        $body = [];
        $contentType = $headers['content-type'] ?? '';
        if (str_contains($contentType, 'application/json')) {
            $raw = file_get_contents('php://input') ?: '';
            if ($raw !== '') {
                $decoded = json_decode($raw, true);
                if (!is_array($decoded)) {
                    throw new HttpException(400, 'INVALID_JSON', 'Некорректный JSON в теле запроса');
                }
                $body = $decoded;
            }
        } elseif ($method === 'POST') {
            $body = $_POST;
        }

        return new self(
            $method,
            $path,
            $_GET,
            $body,
            $_FILES,
            $headers,
            $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0',
        );
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $default;
    }

    public function all(): array
    {
        return $this->body;
    }

    public function query(string $key, mixed $default = null): mixed
    {
        $value = $this->query[$key] ?? $default;
        return is_string($value) ? trim($value) : $value;
    }

    public function param(string $key): ?string
    {
        return $this->params[$key] ?? null;
    }

    /** Числовой параметр маршрута ({id}); некорректное значение → 404. */
    public function intParam(string $key): int
    {
        $value = $this->params[$key] ?? '';
        if (!ctype_digit((string) $value)) {
            throw HttpException::notFound();
        }
        return (int) $value;
    }

    public function userId(): int
    {
        if ($this->user === null) {
            throw HttpException::unauthorized();
        }
        return (int) $this->user['id'];
    }
}

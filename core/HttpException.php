<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Исключение с HTTP-статусом и машиночитаемым кодом ошибки.
 * Перехватывается в App::run() и превращается в JSON-ответ единого формата.
 */
class HttpException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message, $status);
    }

    public static function notFound(string $message = 'Ресурс не найден'): self
    {
        return new self(404, 'NOT_FOUND', $message);
    }

    public static function forbidden(string $message = 'Недостаточно прав'): self
    {
        return new self(403, 'FORBIDDEN', $message);
    }

    public static function unauthorized(string $message = 'Требуется авторизация'): self
    {
        return new self(401, 'UNAUTHENTICATED', $message);
    }

    public static function conflict(string $message, string $code = 'CONFLICT'): self
    {
        return new self(409, $code, $message);
    }

    public static function unprocessable(string $message, array $details = []): self
    {
        return new self(422, 'VALIDATION_ERROR', $message, $details);
    }
}

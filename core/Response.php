<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Ответ API в едином формате.
 *   Успех:  { "success": true,  "data": ..., "meta": {...}, "message": "..." }
 *   Ошибка: { "success": false, "error": { "code": "...", "message": "...", "details": {...} } }
 */
final class Response
{
    private array $headers = [];

    public function __construct(
        private readonly int $status,
        private readonly array $payload,
    ) {
    }

    public static function json(mixed $data = null, int $status = 200, ?string $message = null, ?array $meta = null): self
    {
        $payload = ['success' => true, 'data' => $data];
        if ($message !== null) {
            $payload['message'] = $message;
        }
        if ($meta !== null) {
            $payload['meta'] = $meta;
        }
        return new self($status, $payload);
    }

    public static function created(mixed $data, ?string $message = null): self
    {
        return self::json($data, 201, $message);
    }

    public static function noContent(): self
    {
        return new self(204, []);
    }

    public static function error(int $status, string $code, string $message, array $details = []): self
    {
        $error = ['code' => $code, 'message' => $message];
        if ($details !== []) {
            $error['details'] = $details;
        }
        return new self($status, ['success' => false, 'error' => $error]);
    }

    public function withHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    public function send(): void
    {
        http_response_code($this->status);
        header('Content-Type: application/json; charset=utf-8');
        // Защитные заголовки: API отдаёт только данные, а не HTML
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store');

        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }

        if ($this->status !== 204) {
            echo json_encode(
                $this->payload,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_HEX_TAG | JSON_HEX_AMP
            );
        }
    }
}

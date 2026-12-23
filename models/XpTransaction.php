<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class XpTransaction extends Model
{
    /**
     * Начисляет опыт идемпотентно: если транзакция с таким ключом уже есть,
     * INSERT IGNORE ничего не вставит (UNIQUE user_id + source_type + source_key).
     * Возвращает true, если начисление произошло впервые.
     */
    public function grant(int $userId, int $amount, string $type, string $key, string $description): bool
    {
        return $this->execute(
            'INSERT IGNORE INTO xp_transactions (user_id, amount, source_type, source_key, description, created_at)
             VALUES (:u, :a, :t, :k, :d, UTC_TIMESTAMP())',
            [':u' => $userId, ':a' => $amount, ':t' => $type, ':k' => $key, ':d' => mb_substr($description, 0, 255)]
        ) === 1;
    }

    /** Отменяет начисление (например, если отметку выполнения сняли). Возвращает списанную сумму. */
    public function revoke(int $userId, string $type, string $key): int
    {
        $amount = (int) $this->fetchValue(
            'SELECT amount FROM xp_transactions WHERE user_id = :u AND source_type = :t AND source_key = :k',
            [':u' => $userId, ':t' => $type, ':k' => $key]
        );
        if ($amount !== 0) {
            $this->execute(
                'DELETE FROM xp_transactions WHERE user_id = :u AND source_type = :t AND source_key = :k',
                [':u' => $userId, ':t' => $type, ':k' => $key]
            );
        }
        return $amount;
    }

    public function total(int $userId): int
    {
        return (int) $this->fetchValue('SELECT COALESCE(SUM(amount), 0) FROM xp_transactions WHERE user_id = :u', [':u' => $userId]);
    }

    public function countByType(int $userId, string $type): int
    {
        return (int) $this->fetchValue(
            'SELECT COUNT(*) FROM xp_transactions WHERE user_id = :u AND source_type = :t',
            [':u' => $userId, ':t' => $type]
        );
    }

    public function keysByType(int $userId, string $type): array
    {
        $rows = $this->fetchAll(
            'SELECT source_key FROM xp_transactions WHERE user_id = :u AND source_type = :t',
            [':u' => $userId, ':t' => $type]
        );
        return array_column($rows, 'source_key');
    }

    public function recent(int $userId, int $limit): array
    {
        return $this->fetchAll(
            "SELECT id, amount, source_type, description, created_at FROM xp_transactions
             WHERE user_id = :u ORDER BY created_at DESC, id DESC LIMIT {$limit}",
            [':u' => $userId]
        );
    }
}

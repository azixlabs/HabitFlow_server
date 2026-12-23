<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class Notification extends Model
{
    /**
     * Создаёт уведомление. dedupe_key + UNIQUE(user_id, dedupe_key) защищают
     * от дублей при повторном запуске cron-скрипта или повторном запросе.
     */
    public function create(int $userId, string $type, string $title, string $body, ?array $data = null, ?string $dedupeKey = null): bool
    {
        return $this->execute(
            'INSERT IGNORE INTO notifications (user_id, type, title, body, data, dedupe_key, created_at)
             VALUES (:u, :type, :title, :body, :data, :key, UTC_TIMESTAMP())',
            [
                ':u'     => $userId,
                ':type'  => $type,
                ':title' => mb_substr($title, 0, 150),
                ':body'  => mb_substr($body, 0, 500),
                ':data'  => $data !== null ? json_encode($data, JSON_UNESCAPED_UNICODE) : null,
                ':key'   => $dedupeKey,
            ]
        ) === 1;
    }

    public function paginate(int $userId, bool $unreadOnly, ?string $type, int $limit, int $offset): array
    {
        $where = 'WHERE user_id = :u';
        $params = [':u' => $userId];
        if ($unreadOnly) {
            $where .= ' AND is_read = 0';
        }
        if ($type !== null && in_array($type, ['reminder', 'achievement', 'level_up', 'weekly_summary', 'system'], true)) {
            $where .= ' AND type = :type';
            $params[':type'] = $type;
        }

        $rows = $this->fetchAll(
            "SELECT * FROM notifications {$where} ORDER BY created_at DESC, id DESC LIMIT {$limit} OFFSET {$offset}",
            $params
        );
        $total = (int) $this->fetchValue("SELECT COUNT(*) FROM notifications {$where}", $params);

        return [$rows, $total];
    }

    public function unreadCount(int $userId): int
    {
        return (int) $this->fetchValue('SELECT COUNT(*) FROM notifications WHERE user_id = :u AND is_read = 0', [':u' => $userId]);
    }

    public function markRead(int $id, int $userId): int
    {
        return $this->execute(
            'UPDATE notifications SET is_read = 1, read_at = COALESCE(read_at, UTC_TIMESTAMP()) WHERE id = :id AND user_id = :u',
            [':id' => $id, ':u' => $userId]
        );
    }

    public function exists(int $id, int $userId): bool
    {
        return (bool) $this->fetchValue('SELECT 1 FROM notifications WHERE id = :id AND user_id = :u', [':id' => $id, ':u' => $userId]);
    }

    public function markAllRead(int $userId): int
    {
        return $this->execute(
            'UPDATE notifications SET is_read = 1, read_at = UTC_TIMESTAMP() WHERE user_id = :u AND is_read = 0',
            [':u' => $userId]
        );
    }

    public function delete(int $id, int $userId): int
    {
        return $this->execute('DELETE FROM notifications WHERE id = :id AND user_id = :u', [':id' => $id, ':u' => $userId]);
    }

    public static function present(array $n): array
    {
        return [
            'id'         => (int) $n['id'],
            'type'       => $n['type'],
            'title'      => $n['title'],
            'body'       => $n['body'],
            'data'       => $n['data'] ? json_decode($n['data'], true) : null,
            'is_read'    => (bool) $n['is_read'],
            'created_at' => User::iso($n['created_at']),
        ];
    }
}

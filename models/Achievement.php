<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class Achievement extends Model
{
    /** Все активные достижения с отметкой о получении пользователем. */
    public function forUser(int $userId): array
    {
        return $this->fetchAll(
            'SELECT a.*, ua.unlocked_at
             FROM achievements a
             LEFT JOIN user_achievements ua ON ua.achievement_id = a.id AND ua.user_id = :u
             WHERE a.is_active = 1 OR ua.id IS NOT NULL
             ORDER BY a.sort_order, a.id',
            [':u' => $userId]
        );
    }

    /** Активные достижения, которые пользователь ещё не получил. */
    public function lockedForUser(int $userId): array
    {
        return $this->fetchAll(
            'SELECT a.* FROM achievements a
             WHERE a.is_active = 1
               AND NOT EXISTS (SELECT 1 FROM user_achievements ua WHERE ua.achievement_id = a.id AND ua.user_id = :u)
             ORDER BY a.sort_order',
            [':u' => $userId]
        );
    }

    public function recentForUser(int $userId, int $limit): array
    {
        return $this->fetchAll(
            "SELECT a.*, ua.unlocked_at FROM user_achievements ua
             JOIN achievements a ON a.id = ua.achievement_id
             WHERE ua.user_id = :u ORDER BY ua.unlocked_at DESC, a.sort_order DESC LIMIT {$limit}",
            [':u' => $userId]
        );
    }

    /** Выдаёт достижение. Возвращает true, только если оно выдано впервые (INSERT IGNORE + UNIQUE). */
    public function unlock(int $userId, int $achievementId): bool
    {
        return $this->execute(
            'INSERT IGNORE INTO user_achievements (user_id, achievement_id, unlocked_at) VALUES (:u, :a, UTC_TIMESTAMP())',
            [':u' => $userId, ':a' => $achievementId]
        ) === 1;
    }

    public function countUnlocked(int $userId): int
    {
        return (int) $this->fetchValue('SELECT COUNT(*) FROM user_achievements WHERE user_id = :u', [':u' => $userId]);
    }

    // ------------------------------------------------------------------ admin

    public function all(): array
    {
        return $this->fetchAll(
            'SELECT a.*, (SELECT COUNT(*) FROM user_achievements ua WHERE ua.achievement_id = a.id) AS unlocked_count
             FROM achievements a ORDER BY a.sort_order, a.id'
        );
    }

    public function find(int $id): ?array
    {
        return $this->fetch('SELECT * FROM achievements WHERE id = :id', [':id' => $id]);
    }

    public function codeExists(string $code, int $exceptId = 0): bool
    {
        return (bool) $this->fetchValue('SELECT 1 FROM achievements WHERE code = :c AND id <> :id', [':c' => $code, ':id' => $exceptId]);
    }

    public function save(?int $id, array $d): int
    {
        $params = [
            ':code'  => $d['code'],
            ':title' => $d['title'],
            ':descr' => $d['description'],
            ':icon'  => $d['icon'],
            ':ctype' => $d['condition_type'],
            ':cval'  => $d['condition_value'],
            ':xp'    => $d['xp_reward'],
            ':tier'  => $d['tier'],
            ':act'   => (int) $d['is_active'],
            ':sort'  => $d['sort_order'] ?? 0,
        ];
        if ($id === null) {
            return $this->insert(
                'INSERT INTO achievements (code, title, description, icon, condition_type, condition_value, xp_reward, tier, is_active, sort_order)
                 VALUES (:code, :title, :descr, :icon, :ctype, :cval, :xp, :tier, :act, :sort)',
                $params
            );
        }
        $params[':id'] = $id;
        $this->execute(
            'UPDATE achievements SET code = :code, title = :title, description = :descr, icon = :icon, condition_type = :ctype,
                    condition_value = :cval, xp_reward = :xp, tier = :tier, is_active = :act, sort_order = :sort
             WHERE id = :id',
            $params
        );
        return $id;
    }

    public function delete(int $id): void
    {
        $this->execute('DELETE FROM achievements WHERE id = :id', [':id' => $id]);
    }

    public static function present(array $a): array
    {
        return [
            'id'              => (int) $a['id'],
            'code'            => $a['code'],
            'title'           => $a['title'],
            'description'     => $a['description'],
            'icon'            => $a['icon'],
            'tier'            => $a['tier'],
            'condition_type'  => $a['condition_type'],
            'condition_value' => (int) $a['condition_value'],
            'xp_reward'       => (int) $a['xp_reward'],
            'is_active'       => (bool) $a['is_active'],
            'sort_order'      => (int) $a['sort_order'],
            'unlocked'        => array_key_exists('unlocked_at', $a) ? $a['unlocked_at'] !== null : null,
            'unlocked_at'     => isset($a['unlocked_at']) ? User::iso($a['unlocked_at']) : null,
            'unlocked_count'  => isset($a['unlocked_count']) ? (int) $a['unlocked_count'] : null,
        ];
    }
}

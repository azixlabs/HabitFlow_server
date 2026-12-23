<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Config;
use App\Core\Model;

final class User extends Model
{
    private const SELECT = "
        SELECT u.id, u.first_name, u.last_name, u.email, u.avatar_path, u.status, u.xp, u.level,
               u.created_at, u.last_login_at, u.last_active_at, r.name AS role,
               s.theme, s.timezone, s.notify_reminders, s.notify_achievements, s.notify_weekly_summary
        FROM users u
        JOIN roles r ON r.id = u.role_id
        LEFT JOIN user_settings s ON s.user_id = u.id
    ";

    public function findWithSettings(int $id): ?array
    {
        return $this->fetch(self::SELECT . ' WHERE u.id = :id', [':id' => $id]);
    }

    /** Возвращает пользователя вместе с хешем пароля — только для проверки входа. */
    public function findByEmailForAuth(string $email): ?array
    {
        return $this->fetch(
            'SELECT u.id, u.password_hash, u.status FROM users u WHERE u.email = :email',
            [':email' => $email]
        );
    }

    public function passwordHash(int $id): ?string
    {
        return $this->fetchValue('SELECT password_hash FROM users WHERE id = :id', [':id' => $id]);
    }

    public function emailExists(string $email, ?int $exceptId = null): bool
    {
        return (bool) $this->fetchValue(
            'SELECT 1 FROM users WHERE email = :email AND id <> :id',
            [':email' => $email, ':id' => $exceptId ?? 0]
        );
    }

    public function create(array $data): int
    {
        $roleId = (int) $this->fetchValue("SELECT id FROM roles WHERE name = 'user'");

        $id = $this->insert(
            'INSERT INTO users (role_id, first_name, last_name, email, password_hash)
             VALUES (:role, :first, :last, :email, :hash)',
            [
                ':role'  => $roleId,
                ':first' => $data['first_name'],
                ':last'  => $data['last_name'] ?? '',
                ':email' => $data['email'],
                ':hash'  => password_hash($data['password'], PASSWORD_DEFAULT),
            ]
        );

        $this->execute(
            'INSERT INTO user_settings (user_id, timezone) VALUES (:id, :tz)',
            [':id' => $id, ':tz' => $data['timezone'] ?? 'Europe/Moscow']
        );

        return $id;
    }

    public function updateProfile(int $id, array $data): void
    {
        $this->execute(
            'UPDATE users SET first_name = :first, last_name = :last, email = :email WHERE id = :id',
            [':first' => $data['first_name'], ':last' => $data['last_name'] ?? '', ':email' => $data['email'], ':id' => $id]
        );
    }

    public function updatePassword(int $id, string $password): void
    {
        $this->execute(
            'UPDATE users SET password_hash = :hash WHERE id = :id',
            [':hash' => password_hash($password, PASSWORD_DEFAULT), ':id' => $id]
        );
    }

    public function updateSettings(int $id, array $settings): void
    {
        $allowed = ['theme', 'timezone', 'notify_reminders', 'notify_achievements', 'notify_weekly_summary'];
        $sets = [];
        $params = [':id' => $id];
        foreach ($settings as $key => $value) {
            if (in_array($key, $allowed, true)) {
                $sets[] = "{$key} = :{$key}";
                $params[":{$key}"] = is_bool($value) ? (int) $value : $value;
            }
        }
        if ($sets !== []) {
            $this->execute('UPDATE user_settings SET ' . implode(', ', $sets) . ' WHERE user_id = :id', $params);
        }
    }

    public function setAvatar(int $id, ?string $path): void
    {
        $this->execute('UPDATE users SET avatar_path = :path WHERE id = :id', [':path' => $path, ':id' => $id]);
    }

    public function markLogin(int $id): void
    {
        $this->execute('UPDATE users SET last_login_at = UTC_TIMESTAMP(), last_active_at = UTC_TIMESTAMP() WHERE id = :id', [':id' => $id]);
    }

    /** Обновляем «последнюю активность» не чаще раза в 5 минут, чтобы не нагружать БД. */
    public function touchActivity(int $id, ?string $lastActive): void
    {
        if ($lastActive === null || strtotime($lastActive . ' UTC') < time() - 300) {
            $this->execute('UPDATE users SET last_active_at = UTC_TIMESTAMP() WHERE id = :id', [':id' => $id]);
        }
    }

    public function updateXp(int $id, int $xp, int $level): void
    {
        $this->execute('UPDATE users SET xp = :xp, level = :level WHERE id = :id', [':xp' => $xp, ':level' => $level, ':id' => $id]);
    }

    // ------------------------------------------------------------------ admin

    public function paginate(?string $search, ?string $status, ?string $role, int $limit, int $offset): array
    {
        [$where, $params] = $this->adminFilters($search, $status, $role);

        $rows = $this->fetchAll(
            "SELECT u.id, u.first_name, u.last_name, u.email, u.avatar_path, u.status, u.xp, u.level,
                    u.created_at, u.last_active_at, r.name AS role,
                    (SELECT COUNT(*) FROM habits h WHERE h.user_id = u.id AND h.status = 'active') AS habits_count,
                    (SELECT COUNT(*) FROM habit_logs l WHERE l.user_id = u.id AND l.is_completed = 1) AS completions_count
             FROM users u JOIN roles r ON r.id = u.role_id
             {$where}
             ORDER BY u.created_at DESC
             LIMIT {$limit} OFFSET {$offset}",
            $params
        );

        $total = (int) $this->fetchValue("SELECT COUNT(*) FROM users u JOIN roles r ON r.id = u.role_id {$where}", $params);

        return [$rows, $total];
    }

    private function adminFilters(?string $search, ?string $status, ?string $role): array
    {
        $conditions = [];
        $params = [];
        if ($search !== null && $search !== '') {
            $conditions[] = "(u.email LIKE :s1 OR u.first_name LIKE :s2 OR u.last_name LIKE :s3)";
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $params += [':s1' => $like, ':s2' => $like, ':s3' => $like];
        }
        if (in_array($status, ['active', 'blocked'], true)) {
            $conditions[] = 'u.status = :status';
            $params[':status'] = $status;
        }
        if (in_array($role, ['user', 'admin'], true)) {
            $conditions[] = 'r.name = :role';
            $params[':role'] = $role;
        }
        return [$conditions ? 'WHERE ' . implode(' AND ', $conditions) : '', $params];
    }

    public function setStatus(int $id, string $status): void
    {
        $this->execute('UPDATE users SET status = :status WHERE id = :id', [':status' => $status, ':id' => $id]);
    }

    public function setRole(int $id, string $role): void
    {
        $this->execute(
            'UPDATE users SET role_id = (SELECT id FROM roles WHERE name = :role) WHERE id = :id',
            [':role' => $role, ':id' => $id]
        );
    }

    /** Публичное представление пользователя для API (без служебных полей). */
    public static function present(array $user): array
    {
        $avatar = $user['avatar_path'] ?? null;

        return [
            'id'          => (int) $user['id'],
            'first_name'  => $user['first_name'],
            'last_name'   => $user['last_name'],
            'full_name'   => trim($user['first_name'] . ' ' . $user['last_name']),
            'email'       => $user['email'],
            'role'        => $user['role'],
            'status'      => $user['status'],
            'avatar_url'  => $avatar ? Config::get('app.url') . $avatar : null,
            'created_at'  => self::iso($user['created_at']),
            'last_active_at' => self::iso($user['last_active_at'] ?? null),
            'settings'    => isset($user['timezone']) ? [
                'theme'                 => $user['theme'],
                'timezone'              => $user['timezone'],
                'notify_reminders'      => (bool) $user['notify_reminders'],
                'notify_achievements'   => (bool) $user['notify_achievements'],
                'notify_weekly_summary' => (bool) $user['notify_weekly_summary'],
            ] : null,
        ];
    }

    /** DATETIME из БД хранится в UTC → отдаём в ISO-8601 с явным смещением. */
    public static function iso(?string $datetime): ?string
    {
        return $datetime ? str_replace(' ', 'T', $datetime) . 'Z' : null;
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use PDO;

/**
 * Агрегированная статистика платформы для административной панели.
 * Даты считаются в UTC (часовой пояс сервера БД).
 */
final class AdminStatsService
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::pdo();
    }

    private function value(string $sql, array $params = []): int
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    private function rows(string $sql, array $params = []): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public function summary(): array
    {
        return [
            'users_total'        => $this->value('SELECT COUNT(*) FROM users'),
            'users_active_7d'    => $this->value('SELECT COUNT(*) FROM users WHERE last_active_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY'),
            'users_active_30d'   => $this->value('SELECT COUNT(*) FROM users WHERE last_active_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY'),
            'users_blocked'      => $this->value("SELECT COUNT(*) FROM users WHERE status = 'blocked'"),
            'users_new_7d'       => $this->value('SELECT COUNT(*) FROM users WHERE created_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY'),
            'users_new_prev_7d'  => $this->value('SELECT COUNT(*) FROM users WHERE created_at >= UTC_TIMESTAMP() - INTERVAL 14 DAY AND created_at < UTC_TIMESTAMP() - INTERVAL 7 DAY'),
            'habits_total'       => $this->value('SELECT COUNT(*) FROM habits'),
            'habits_active'      => $this->value("SELECT COUNT(*) FROM habits WHERE status = 'active'"),
            'completions_total'  => $this->value('SELECT COUNT(*) FROM habit_logs WHERE is_completed = 1'),
            'completions_7d'     => $this->value('SELECT COUNT(*) FROM habit_logs WHERE is_completed = 1 AND log_date >= UTC_DATE() - INTERVAL 6 DAY'),
            'completions_prev_7d'=> $this->value('SELECT COUNT(*) FROM habit_logs WHERE is_completed = 1 AND log_date >= UTC_DATE() - INTERVAL 13 DAY AND log_date < UTC_DATE() - INTERVAL 6 DAY'),
            'achievements_unlocked' => $this->value('SELECT COUNT(*) FROM user_achievements'),
            'templates_active'   => $this->value('SELECT COUNT(*) FROM habit_templates WHERE is_active = 1'),
        ];
    }

    /** Ряды по дням: регистрации, выполнения, активные пользователи (DAU по отметкам). */
    public function series(int $days): array
    {
        $from = gmdate('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
        $to = gmdate('Y-m-d');

        $registrations = $this->indexBy($this->rows(
            'SELECT DATE(created_at) AS d, COUNT(*) AS c FROM users WHERE created_at >= :from GROUP BY DATE(created_at)',
            [':from' => $from]
        ));
        $completions = $this->indexBy($this->rows(
            'SELECT log_date AS d, COUNT(*) AS c FROM habit_logs WHERE is_completed = 1 AND log_date >= :from GROUP BY log_date',
            [':from' => $from]
        ));
        $active = $this->indexBy($this->rows(
            'SELECT log_date AS d, COUNT(DISTINCT user_id) AS c FROM habit_logs WHERE log_date >= :from GROUP BY log_date',
            [':from' => $from]
        ));

        $series = [];
        $cumulative = $this->value('SELECT COUNT(*) FROM users WHERE created_at < :from', [':from' => $from]);
        foreach (Clock::range($from, $to) as $date) {
            $cumulative += $registrations[$date] ?? 0;
            $series[] = [
                'date'          => $date,
                'registrations' => $registrations[$date] ?? 0,
                'users_total'   => $cumulative,
                'completions'   => $completions[$date] ?? 0,
                'active_users'  => $active[$date] ?? 0,
            ];
        }
        return $series;
    }

    /** Популярность категорий: число привычек и выполнений. */
    public function categories(): array
    {
        return array_map(fn ($r) => [
            'id'          => $r['id'] !== null ? (int) $r['id'] : null,
            'name'        => $r['name'] ?? 'Без категории',
            'color'       => $r['color'] ?? '#8a8f98',
            'habits'      => (int) $r['habits'],
            'users'       => (int) $r['users'],
            'completions' => (int) $r['completions'],
        ], $this->rows(
            'SELECT c.id, c.name, c.color,
                    COUNT(DISTINCT h.id) AS habits,
                    COUNT(DISTINCT h.user_id) AS users,
                    (SELECT COUNT(*) FROM habit_logs l JOIN habits h2 ON h2.id = l.habit_id
                      WHERE h2.category_id = c.id AND l.is_completed = 1) AS completions
             FROM categories c
             LEFT JOIN habits h ON h.category_id = c.id
             WHERE c.user_id IS NULL
             GROUP BY c.id, c.name, c.color
             ORDER BY habits DESC, completions DESC'
        ));
    }

    public function topTemplates(int $limit = 5): array
    {
        return array_map(fn ($r) => [
            'id'         => (int) $r['id'],
            'name'       => $r['name'],
            'icon'       => $r['icon'],
            'color'      => $r['color'],
            'uses_count' => (int) $r['uses_count'],
        ], $this->rows("SELECT id, name, icon, color, uses_count FROM habit_templates ORDER BY uses_count DESC LIMIT {$limit}"));
    }

    public function distribution(): array
    {
        $types = $this->rows('SELECT habit_type AS k, COUNT(*) AS c FROM habits GROUP BY habit_type');
        $freq = $this->rows('SELECT frequency_type AS k, COUNT(*) AS c FROM habits GROUP BY frequency_type');
        $map = fn ($rows) => array_map(fn ($r) => ['key' => $r['k'], 'count' => (int) $r['c']], $rows);
        return ['habit_types' => $map($types), 'frequencies' => $map($freq)];
    }

    /** Самые активные пользователи за 30 дней. */
    public function topUsers(int $limit = 5): array
    {
        return array_map(fn ($r) => [
            'id'          => (int) $r['id'],
            'full_name'   => trim($r['first_name'] . ' ' . $r['last_name']),
            'email'       => $r['email'],
            'level'       => (int) $r['level'],
            'completions' => (int) $r['completions'],
        ], $this->rows(
            "SELECT u.id, u.first_name, u.last_name, u.email, u.level, COUNT(l.id) AS completions
             FROM users u
             JOIN habit_logs l ON l.user_id = u.id AND l.is_completed = 1 AND l.log_date >= UTC_DATE() - INTERVAL 29 DAY
             GROUP BY u.id, u.first_name, u.last_name, u.email, u.level
             ORDER BY completions DESC LIMIT {$limit}"
        ));
    }

    private function indexBy(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $result[$row['d']] = (int) $row['c'];
        }
        return $result;
    }
}

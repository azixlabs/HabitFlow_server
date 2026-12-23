<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class Habit extends Model
{
    private const SELECT = "
        SELECT h.*,
               c.name AS category_name, c.color AS category_color, c.icon AS category_icon,
               r.remind_time, r.is_enabled AS reminder_enabled,
               (SELECT GROUP_CONCAT(s.weekday ORDER BY s.weekday) FROM habit_schedules s WHERE s.habit_id = h.id) AS weekdays
        FROM habits h
        LEFT JOIN categories c ON c.id = h.category_id
        LEFT JOIN reminders r ON r.habit_id = h.id
    ";

    /** Привычка конкретного пользователя (проверка принадлежности встроена в запрос). */
    public function findForUser(int $id, int $userId): ?array
    {
        return $this->fetch(self::SELECT . ' WHERE h.id = :id AND h.user_id = :u', [':id' => $id, ':u' => $userId]);
    }

    public function listForUser(int $userId, ?string $status = null, ?int $categoryId = null): array
    {
        $sql = self::SELECT . ' WHERE h.user_id = :u';
        $params = [':u' => $userId];
        if ($status !== null) {
            $sql .= ' AND h.status = :status';
            $params[':status'] = $status;
        }
        if ($categoryId !== null) {
            $sql .= ' AND h.category_id = :cat';
            $params[':cat'] = $categoryId;
        }
        return $this->fetchAll($sql . ' ORDER BY h.sort_order, h.id', $params);
    }

    /**
     * Привычки, которые могли быть активны в диапазоне дат (в т.ч. архивные —
     * чтобы история и статистика за прошлые периоды оставались корректными).
     */
    public function inRange(int $userId, string $from, string $to, ?int $categoryId = null): array
    {
        $sql = self::SELECT . '
            WHERE h.user_id = :u
              AND h.start_date <= :to
              AND (h.end_date IS NULL OR h.end_date >= :from)
              AND (h.archived_at IS NULL OR DATE(h.archived_at) >= :from2)';
        // Запас в один день: archived_at хранится в UTC, а даты — в часовом поясе пользователя
        $fromShifted = (new \DateTimeImmutable($from))->modify('-1 day')->format('Y-m-d');
        $params = [':u' => $userId, ':to' => $to, ':from' => $from, ':from2' => $fromShifted];
        if ($categoryId !== null) {
            $sql .= ' AND h.category_id = :cat';
            $params[':cat'] = $categoryId;
        }
        return $this->fetchAll($sql . ' ORDER BY h.sort_order, h.id', $params);
    }

    public function countForUser(int $userId, bool $includeArchived = true): int
    {
        $sql = 'SELECT COUNT(*) FROM habits WHERE user_id = :u' . ($includeArchived ? '' : " AND status = 'active'");
        return (int) $this->fetchValue($sql, [':u' => $userId]);
    }

    public function create(int $userId, array $d): int
    {
        $sort = (int) $this->fetchValue('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM habits WHERE user_id = :u', [':u' => $userId]);

        return $this->insert(
            'INSERT INTO habits (user_id, category_id, template_id, name, description, icon, color, habit_type,
                                 target_value, unit, frequency_type, times_per_week, start_date, end_date, sort_order)
             VALUES (:u, :cat, :tpl, :name, :descr, :icon, :color, :type, :target, :unit, :freq, :tpw, :start, :end, :sort)',
            [
                ':u'      => $userId,
                ':cat'    => $d['category_id'],
                ':tpl'    => $d['template_id'] ?? null,
                ':name'   => $d['name'],
                ':descr'  => $d['description'],
                ':icon'   => $d['icon'],
                ':color'  => $d['color'],
                ':type'   => $d['habit_type'],
                ':target' => $d['target_value'],
                ':unit'   => $d['unit'],
                ':freq'   => $d['frequency_type'],
                ':tpw'    => $d['times_per_week'],
                ':start'  => $d['start_date'],
                ':end'    => $d['end_date'],
                ':sort'   => $sort,
            ]
        );
    }

    public function update(int $id, array $d): void
    {
        $this->execute(
            'UPDATE habits SET category_id = :cat, name = :name, description = :descr, icon = :icon, color = :color,
                    habit_type = :type, target_value = :target, unit = :unit, frequency_type = :freq,
                    times_per_week = :tpw, start_date = :start, end_date = :end
             WHERE id = :id',
            [
                ':cat'    => $d['category_id'],
                ':name'   => $d['name'],
                ':descr'  => $d['description'],
                ':icon'   => $d['icon'],
                ':color'  => $d['color'],
                ':type'   => $d['habit_type'],
                ':target' => $d['target_value'],
                ':unit'   => $d['unit'],
                ':freq'   => $d['frequency_type'],
                ':tpw'    => $d['times_per_week'],
                ':start'  => $d['start_date'],
                ':end'    => $d['end_date'],
                ':id'     => $id,
            ]
        );
    }

    /** Перезаписывает дни недели для привычки. */
    public function syncSchedule(int $habitId, array $weekdays): void
    {
        $this->execute('DELETE FROM habit_schedules WHERE habit_id = :id', [':id' => $habitId]);
        $stmt = $this->db->prepare('INSERT INTO habit_schedules (habit_id, weekday) VALUES (:id, :day)');
        foreach ($weekdays as $day) {
            $stmt->execute([':id' => $habitId, ':day' => (int) $day]);
        }
    }

    /** Создаёт, обновляет или удаляет напоминание привычки. */
    public function syncReminder(int $habitId, int $userId, ?string $time): void
    {
        if ($time === null) {
            $this->execute('DELETE FROM reminders WHERE habit_id = :id', [':id' => $habitId]);
            return;
        }
        $this->execute(
            'INSERT INTO reminders (habit_id, user_id, remind_time, is_enabled) VALUES (:id, :u, :t, 1)
             ON DUPLICATE KEY UPDATE remind_time = VALUES(remind_time), is_enabled = 1,
                 last_sent_date = IF(remind_time = VALUES(remind_time), last_sent_date, NULL)',
            [':id' => $habitId, ':u' => $userId, ':t' => $time . ':00']
        );
    }

    public function setStatus(int $id, string $status): void
    {
        $this->execute(
            "UPDATE habits SET status = :status, archived_at = IF(:s2 = 'archived', UTC_TIMESTAMP(), NULL) WHERE id = :id",
            [':status' => $status, ':s2' => $status, ':id' => $id]
        );
    }

    public function delete(int $id): void
    {
        // Логи, расписание и напоминания удаляются каскадно (ON DELETE CASCADE)
        $this->execute('DELETE FROM habits WHERE id = :id', [':id' => $id]);
    }

    /** Нормализует строку БД: числа, массив дней недели. */
    public static function normalize(array $h): array
    {
        $h['id'] = (int) $h['id'];
        $h['target_value'] = (float) $h['target_value'];
        $h['times_per_week'] = $h['times_per_week'] !== null ? (int) $h['times_per_week'] : null;
        $h['weekdays'] = $h['weekdays'] ? array_map('intval', explode(',', (string) $h['weekdays'])) : [];
        return $h;
    }

    public static function present(array $h): array
    {
        $h = isset($h['weekdays']) && is_array($h['weekdays']) ? $h : self::normalize($h);

        return [
            'id'             => $h['id'],
            'name'           => $h['name'],
            'description'    => $h['description'],
            'icon'           => $h['icon'],
            'color'          => $h['color'],
            'habit_type'     => $h['habit_type'],
            'target_value'   => $h['target_value'],
            'unit'           => $h['unit'],
            'frequency_type' => $h['frequency_type'],
            'times_per_week' => $h['times_per_week'],
            'weekdays'       => $h['weekdays'],
            'start_date'     => $h['start_date'],
            'end_date'       => $h['end_date'],
            'status'         => $h['status'],
            'archived_at'    => User::iso($h['archived_at']),
            'category_id'    => $h['category_id'] !== null ? (int) $h['category_id'] : null,
            'category'       => $h['category_id'] !== null && isset($h['category_name']) ? [
                'id'    => (int) $h['category_id'],
                'name'  => $h['category_name'],
                'color' => $h['category_color'],
                'icon'  => $h['category_icon'],
            ] : null,
            'template_id'    => $h['template_id'] !== null ? (int) $h['template_id'] : null,
            'reminder'       => $h['remind_time'] ? [
                'time'    => substr((string) $h['remind_time'], 0, 5),
                'enabled' => (bool) $h['reminder_enabled'],
            ] : null,
            'created_at'     => User::iso($h['created_at']),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class HabitLog extends Model
{
    public function find(int $habitId, string $date): ?array
    {
        return $this->fetch(
            'SELECT * FROM habit_logs WHERE habit_id = :h AND log_date = :d',
            [':h' => $habitId, ':d' => $date]
        );
    }

    public function forHabit(int $habitId, ?string $from = null, ?string $to = null): array
    {
        $sql = 'SELECT * FROM habit_logs WHERE habit_id = :h';
        $params = [':h' => $habitId];
        if ($from !== null) {
            $sql .= ' AND log_date >= :from';
            $params[':from'] = $from;
        }
        if ($to !== null) {
            $sql .= ' AND log_date <= :to';
            $params[':to'] = $to;
        }
        return $this->fetchAll($sql . ' ORDER BY log_date DESC', $params);
    }

    /** Логи нескольких привычек за период — для построения матрицы прогресса. */
    public function forHabits(array $habitIds, string $from, string $to): array
    {
        if ($habitIds === []) {
            return [];
        }
        [$in, $params] = $this->inClause($habitIds);
        $params[':from'] = $from;
        $params[':to'] = $to;

        return $this->fetchAll(
            "SELECT habit_id, log_date, value, is_completed, note
             FROM habit_logs WHERE habit_id IN ({$in}) AND log_date BETWEEN :from AND :to",
            $params
        );
    }

    /**
     * Вставка или обновление записи за дату.
     * Уникальный ключ (habit_id, log_date) не допускает дубликатов:
     * повторный запрос обновит существующую запись, а не создаст новую.
     */
    public function upsert(int $habitId, int $userId, string $date, float $value, bool $completed, ?string $note): void
    {
        $this->execute(
            'INSERT INTO habit_logs (habit_id, user_id, log_date, value, is_completed, note)
             VALUES (:h, :u, :d, :v, :c, :n)
             ON DUPLICATE KEY UPDATE value = VALUES(value), is_completed = VALUES(is_completed),
                                     note = IF(:n2 IS NULL, note, VALUES(note))',
            [':h' => $habitId, ':u' => $userId, ':d' => $date, ':v' => $value, ':c' => (int) $completed,
             ':n' => $note ?? '', ':n2' => $note]
        );
    }

    public function delete(int $habitId, string $date): int
    {
        return $this->execute('DELETE FROM habit_logs WHERE habit_id = :h AND log_date = :d', [':h' => $habitId, ':d' => $date]);
    }

    /** Отсортированный список дат, в которые выполнена хотя бы одна привычка. */
    public function activeDates(int $userId, ?string $to = null): array
    {
        $sql = 'SELECT DISTINCT log_date FROM habit_logs WHERE user_id = :u AND is_completed = 1';
        $params = [':u' => $userId];
        if ($to !== null) {
            $sql .= ' AND log_date <= :to';
            $params[':to'] = $to;
        }
        $rows = $this->fetchAll($sql . ' ORDER BY log_date', $params);
        return array_column($rows, 'log_date');
    }

    public function totalCompletions(int $userId): int
    {
        return (int) $this->fetchValue('SELECT COUNT(*) FROM habit_logs WHERE user_id = :u AND is_completed = 1', [':u' => $userId]);
    }

    /** Даты выполнений по каждой привычке пользователя: [habit_id => [date, ...]] */
    public function completedDatesByHabit(int $userId): array
    {
        $rows = $this->fetchAll(
            'SELECT habit_id, log_date FROM habit_logs WHERE user_id = :u AND is_completed = 1 ORDER BY log_date',
            [':u' => $userId]
        );
        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['habit_id']][] = $row['log_date'];
        }
        return $result;
    }

    public static function present(array $log, ?float $target = null): array
    {
        $value = (float) $log['value'];
        return [
            'date'         => $log['log_date'],
            'value'        => $value,
            'is_completed' => (bool) $log['is_completed'],
            'progress'     => $target ? min(1.0, round($value / $target, 4)) : ((bool) $log['is_completed'] ? 1.0 : 0.0),
            'note'         => $log['note'] ?? '',
        ];
    }
}

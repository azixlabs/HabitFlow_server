<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class Template extends Model
{
    private const SELECT = '
        SELECT t.*, c.name AS category_name, c.color AS category_color, c.icon AS category_icon
        FROM habit_templates t
        LEFT JOIN categories c ON c.id = t.category_id
    ';

    public function search(?string $query, ?int $categoryId, ?string $type, bool $onlyActive = true): array
    {
        $conditions = [];
        $params = [];
        if ($onlyActive) {
            $conditions[] = 't.is_active = 1';
        }
        if ($query !== null && $query !== '') {
            $conditions[] = '(t.name LIKE :q1 OR t.description LIKE :q2)';
            $like = '%' . addcslashes($query, '%_\\') . '%';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
        }
        if ($categoryId !== null) {
            $conditions[] = 't.category_id = :cat';
            $params[':cat'] = $categoryId;
        }
        if (in_array($type, ['check', 'quantity', 'duration'], true)) {
            $conditions[] = 't.habit_type = :type';
            $params[':type'] = $type;
        }

        $where = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';
        return $this->fetchAll(self::SELECT . " {$where} ORDER BY t.uses_count DESC, t.name", $params);
    }

    public function find(int $id, bool $onlyActive = true): ?array
    {
        return $this->fetch(
            self::SELECT . ' WHERE t.id = :id' . ($onlyActive ? ' AND t.is_active = 1' : ''),
            [':id' => $id]
        );
    }

    public function incrementUses(int $id): void
    {
        $this->execute('UPDATE habit_templates SET uses_count = uses_count + 1 WHERE id = :id', [':id' => $id]);
    }

    public function save(?int $id, array $d): int
    {
        $params = [
            ':cat'    => $d['category_id'],
            ':name'   => $d['name'],
            ':descr'  => $d['description'] ?? '',
            ':icon'   => $d['icon'],
            ':color'  => $d['color'],
            ':type'   => $d['habit_type'],
            ':target' => $d['target_value'],
            ':unit'   => $d['unit'] ?? '',
            ':freq'   => $d['frequency_type'],
            ':days'   => $d['weekdays'] ? implode(',', $d['weekdays']) : null,
            ':tpw'    => $d['times_per_week'],
            ':diff'   => $d['difficulty'],
            ':active' => (int) $d['is_active'],
        ];

        if ($id === null) {
            return $this->insert(
                'INSERT INTO habit_templates (category_id, name, description, icon, color, habit_type, target_value, unit,
                                              frequency_type, weekdays, times_per_week, difficulty, is_active)
                 VALUES (:cat, :name, :descr, :icon, :color, :type, :target, :unit, :freq, :days, :tpw, :diff, :active)',
                $params
            );
        }

        $params[':id'] = $id;
        $this->execute(
            'UPDATE habit_templates SET category_id = :cat, name = :name, description = :descr, icon = :icon, color = :color,
                    habit_type = :type, target_value = :target, unit = :unit, frequency_type = :freq, weekdays = :days,
                    times_per_week = :tpw, difficulty = :diff, is_active = :active
             WHERE id = :id',
            $params
        );
        return $id;
    }

    public function delete(int $id): void
    {
        $this->execute('DELETE FROM habit_templates WHERE id = :id', [':id' => $id]);
    }

    public static function present(array $t): array
    {
        return [
            'id'             => (int) $t['id'],
            'name'           => $t['name'],
            'description'    => $t['description'],
            'icon'           => $t['icon'],
            'color'          => $t['color'],
            'habit_type'     => $t['habit_type'],
            'target_value'   => (float) $t['target_value'],
            'unit'           => $t['unit'],
            'frequency_type' => $t['frequency_type'],
            'weekdays'       => $t['weekdays'] ? array_map('intval', explode(',', $t['weekdays'])) : [],
            'times_per_week' => $t['times_per_week'] !== null ? (int) $t['times_per_week'] : null,
            'difficulty'     => $t['difficulty'],
            'is_active'      => (bool) $t['is_active'],
            'uses_count'     => (int) $t['uses_count'],
            'category_id'    => $t['category_id'] !== null ? (int) $t['category_id'] : null,
            'category'       => $t['category_id'] !== null ? [
                'id'    => (int) $t['category_id'],
                'name'  => $t['category_name'],
                'color' => $t['category_color'],
                'icon'  => $t['category_icon'],
            ] : null,
        ];
    }
}

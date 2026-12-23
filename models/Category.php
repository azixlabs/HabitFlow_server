<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class Category extends Model
{
    /** Системные категории + собственные категории пользователя. */
    public function forUser(int $userId): array
    {
        return $this->fetchAll(
            "SELECT c.*,
                    (SELECT COUNT(*) FROM habits h WHERE h.category_id = c.id AND h.user_id = :u1 AND h.status = 'active') AS habits_count
             FROM categories c
             WHERE c.user_id IS NULL OR c.user_id = :u2
             ORDER BY c.user_id IS NULL DESC, c.sort_order, c.name",
            [':u1' => $userId, ':u2' => $userId]
        );
    }

    public function system(): array
    {
        return $this->fetchAll(
            "SELECT c.*,
                    (SELECT COUNT(*) FROM habits h WHERE h.category_id = c.id) AS habits_count,
                    (SELECT COUNT(*) FROM habit_templates t WHERE t.category_id = c.id) AS templates_count
             FROM categories c WHERE c.user_id IS NULL ORDER BY c.sort_order, c.name"
        );
    }

    public function find(int $id): ?array
    {
        return $this->fetch('SELECT * FROM categories WHERE id = :id', [':id' => $id]);
    }

    /** Категория доступна пользователю, если она системная или принадлежит ему. */
    public function isAccessible(int $id, int $userId): bool
    {
        return (bool) $this->fetchValue(
            'SELECT 1 FROM categories WHERE id = :id AND (user_id IS NULL OR user_id = :u)',
            [':id' => $id, ':u' => $userId]
        );
    }

    public function slugExists(string $slug, ?int $userId, int $exceptId = 0): bool
    {
        $sql = $userId === null
            ? 'SELECT 1 FROM categories WHERE slug = :slug AND user_id IS NULL AND id <> :id'
            : 'SELECT 1 FROM categories WHERE slug = :slug AND (user_id = :u OR user_id IS NULL) AND id <> :id';
        $params = [':slug' => $slug, ':id' => $exceptId];
        if ($userId !== null) {
            $params[':u'] = $userId;
        }
        return (bool) $this->fetchValue($sql, $params);
    }

    public function create(?int $userId, array $data): int
    {
        return $this->insert(
            'INSERT INTO categories (user_id, name, slug, icon, color, sort_order)
             VALUES (:u, :name, :slug, :icon, :color, :sort)',
            [
                ':u'     => $userId,
                ':name'  => $data['name'],
                ':slug'  => $data['slug'],
                ':icon'  => $data['icon'] ?? 'circle',
                ':color' => $data['color'] ?? '#10b981',
                ':sort'  => $data['sort_order'] ?? 0,
            ]
        );
    }

    public function update(int $id, array $data): void
    {
        $this->execute(
            'UPDATE categories SET name = :name, slug = :slug, icon = :icon, color = :color, sort_order = :sort WHERE id = :id',
            [
                ':name'  => $data['name'],
                ':slug'  => $data['slug'],
                ':icon'  => $data['icon'],
                ':color' => $data['color'],
                ':sort'  => $data['sort_order'] ?? 0,
                ':id'    => $id,
            ]
        );
    }

    public function delete(int $id): void
    {
        // Привычки и шаблоны не удаляются: внешние ключи ON DELETE SET NULL
        $this->execute('DELETE FROM categories WHERE id = :id', [':id' => $id]);
    }

    public static function slugify(string $name): string
    {
        $map = [
            'а'=>'a','б'=>'b','в'=>'v','г'=>'g','д'=>'d','е'=>'e','ё'=>'e','ж'=>'zh','з'=>'z','и'=>'i','й'=>'y',
            'к'=>'k','л'=>'l','м'=>'m','н'=>'n','о'=>'o','п'=>'p','р'=>'r','с'=>'s','т'=>'t','у'=>'u','ф'=>'f',
            'х'=>'h','ц'=>'c','ч'=>'ch','ш'=>'sh','щ'=>'sch','ъ'=>'','ы'=>'y','ь'=>'','э'=>'e','ю'=>'yu','я'=>'ya',
        ];
        $slug = strtr(mb_strtolower($name), $map);
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');
        return $slug !== '' ? substr($slug, 0, 60) : 'category-' . bin2hex(random_bytes(3));
    }

    public static function present(array $c): array
    {
        return [
            'id'           => (int) $c['id'],
            'name'         => $c['name'],
            'slug'         => $c['slug'],
            'icon'         => $c['icon'],
            'color'        => $c['color'],
            'sort_order'   => (int) $c['sort_order'],
            'is_system'    => $c['user_id'] === null,
            'habits_count' => isset($c['habits_count']) ? (int) $c['habits_count'] : null,
            'templates_count' => isset($c['templates_count']) ? (int) $c['templates_count'] : null,
        ];
    }
}

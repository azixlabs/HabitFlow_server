<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class Reminder extends Model
{
    /**
     * Включённые напоминания активных привычек у активных пользователей,
     * разрешивших напоминания в настройках.
     */
    public function dueCandidates(): array
    {
        return $this->fetchAll(
            "SELECT r.id, r.habit_id, r.user_id, r.remind_time, r.last_sent_date, s.timezone,
                    h.name AS habit_name
             FROM reminders r
             JOIN habits h ON h.id = r.habit_id AND h.status = 'active'
             JOIN users u ON u.id = r.user_id AND u.status = 'active'
             JOIN user_settings s ON s.user_id = r.user_id AND s.notify_reminders = 1
             WHERE r.is_enabled = 1"
        );
    }

    public function markSent(int $id, string $localDate): void
    {
        $this->execute('UPDATE reminders SET last_sent_date = :d WHERE id = :id', [':d' => $localDate, ':id' => $id]);
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use App\Models\Achievement;
use App\Models\Habit;
use App\Models\HabitLog;
use App\Models\Notification;
use App\Models\User;
use App\Models\XpTransaction;

/**
 * Геймификация: опыт (XP), уровни и достижения. Все расчёты — только на сервере.
 *
 * Идемпотентность (повторный запрос не даёт повторной награды):
 *   • каждое начисление XP имеет уникальный ключ источника (habit:{id}:{date},
 *     perfect:{date}, achievement:{id}) — UNIQUE-индекс в xp_transactions;
 *   • достижение выдаётся через INSERT IGNORE в user_achievements с UNIQUE(user_id, achievement_id).
 *
 * Снятие отметки отменяет XP за неё (транзакция удаляется), поэтому «накрутить»
 * опыт многократным включением/выключением отметки невозможно.
 *
 * Уровни: порог уровня L = 50 · L · (L − 1) XP (0, 100, 300, 600, 1000, …) —
 * каждый следующий уровень требует на 100 XP больше предыдущего.
 */
final class GamificationService
{
    private XpTransaction $xp;
    private Achievement $achievements;
    private Notification $notifications;
    private User $users;

    public function __construct()
    {
        $this->xp = new XpTransaction();
        $this->achievements = new Achievement();
        $this->notifications = new Notification();
        $this->users = new User();
    }

    // ------------------------------------------------------------------ уровни

    public static function levelForXp(int $xp): int
    {
        return max(1, (int) floor((1 + sqrt(1 + 8 * $xp / 100)) / 2));
    }

    public static function thresholdForLevel(int $level): int
    {
        return 50 * $level * ($level - 1);
    }

    public static function levelInfo(int $xp): array
    {
        $level = self::levelForXp($xp);
        $start = self::thresholdForLevel($level);
        $next = self::thresholdForLevel($level + 1);

        return [
            'level'          => $level,
            'xp'             => $xp,
            'level_start_xp' => $start,
            'next_level_xp'  => $next,
            'xp_to_next'     => $next - $xp,
            'progress'       => round(($xp - $start) / max(1, $next - $start), 4),
        ];
    }

    // ------------------------------------------------------------------ события

    /**
     * Вызывается после любого изменения отметки выполнения.
     * Возвращает результат для анимаций на клиенте: сколько XP получено,
     * новые достижения, повышение уровня, «идеальный день».
     */
    public function onLogChanged(int $userId, array $habit, string $date, bool $wasCompleted, bool $isCompleted, string $today, string $timezone): array
    {
        return Database::transaction(function () use ($userId, $habit, $date, $wasCompleted, $isCompleted, $today, $timezone) {
            $before = $this->users->findWithSettings($userId);
            $key = "habit:{$habit['id']}:{$date}";

            if (!$wasCompleted && $isCompleted) {
                $this->xp->grant($userId, (int) Config::get('app.gamification.xp_per_completion'), 'habit_completion', $key, 'Выполнено: ' . $habit['name']);
            } elseif ($wasCompleted && !$isCompleted) {
                $this->xp->revoke($userId, 'habit_completion', $key);
            }

            $perfect = $this->syncPerfectDay($userId, $date, $today, $timezone);
            $unlocked = $this->evaluateAchievements($userId, $before);
            $after = $this->recalculate($userId, $before);

            return [
                'xp_delta'         => $after['xp'] - (int) $before['xp'],
                'level'            => self::levelInfo($after['xp']),
                'level_up'         => $after['level'] > (int) $before['level'],
                'perfect_day'      => $perfect,
                'new_achievements' => array_map([Achievement::class, 'present'], $unlocked),
            ];
        });
    }

    /** Проверка достижений после создания привычки («Архитектор»). */
    public function onHabitCreated(int $userId): array
    {
        return Database::transaction(function () use ($userId) {
            $before = $this->users->findWithSettings($userId);
            $unlocked = $this->evaluateAchievements($userId, $before);
            $this->recalculate($userId, $before);
            return array_map([Achievement::class, 'present'], $unlocked);
        });
    }

    /** При удалении привычки отменяем опыт, начисленный за её выполнения. */
    public function onHabitDeleted(int $userId, int $habitId): void
    {
        Database::transaction(function () use ($userId, $habitId) {
            $before = $this->users->findWithSettings($userId);
            Database::pdo()->prepare(
                "DELETE FROM xp_transactions WHERE user_id = :u AND source_type = 'habit_completion' AND source_key LIKE :k"
            )->execute([':u' => $userId, ':k' => "habit:{$habitId}:%"]);
            $this->recalculate($userId, $before, false);
        });
    }

    /**
     * Полная синхронизация (при входе): досчитывает «идеальные дни» за последние
     * 120 дней и выдаёт достижения, условия которых уже выполнены.
     */
    public function sync(int $userId, string $timezone): void
    {
        Database::transaction(function () use ($userId, $timezone) {
            $before = $this->users->findWithSettings($userId);
            $today = Clock::today($timezone);
            $matrix = (new ProgressService())->build($userId, Clock::addDays($today, -119), $today, $today, $timezone);

            $granted = array_flip($this->xp->keysByType($userId, 'perfect_day'));
            foreach ($matrix['days'] as $date => $day) {
                $key = "perfect:{$date}";
                if ($day['perfect'] && !isset($granted[$key])) {
                    $this->xp->grant($userId, (int) Config::get('app.gamification.xp_perfect_day'), 'perfect_day', $key, 'Идеальный день');
                } elseif (!$day['perfect'] && isset($granted[$key])) {
                    $this->xp->revoke($userId, 'perfect_day', $key);
                }
            }

            $this->evaluateAchievements($userId, $before);
            $this->recalculate($userId, $before);
        });
    }

    // ------------------------------------------------------------------ внутреннее

    /** Начисляет или отменяет бонус за «идеальный день». */
    private function syncPerfectDay(int $userId, string $date, string $today, string $timezone): bool
    {
        $day = (new ProgressService())->daySummary($userId, $date, $today, $timezone);
        $key = "perfect:{$date}";

        if ($day['perfect']) {
            $this->xp->grant($userId, (int) Config::get('app.gamification.xp_perfect_day'), 'perfect_day', $key, 'Идеальный день');
            return true;
        }
        $this->xp->revoke($userId, 'perfect_day', $key);
        return false;
    }

    /** Текущие значения метрик, от которых зависят условия достижений. */
    public function metrics(int $userId, string $today, ?int $level = null): array
    {
        $logs = new HabitLog();
        $streak = StreakService::activity($logs->activeDates($userId, $today), $today);

        return [
            'total_completions' => $logs->totalCompletions($userId),
            'activity_streak'   => $streak['longest'],
            'perfect_days'      => $this->xp->countByType($userId, 'perfect_day'),
            'habits_created'    => (new Habit())->countForUser($userId),
            'level'             => $level ?? self::levelForXp($this->xp->total($userId)),
        ];
    }

    /** Выдаёт все достижения, условия которых выполнены. Возвращает новые. */
    private function evaluateAchievements(int $userId, array $user): array
    {
        $locked = $this->achievements->lockedForUser($userId);
        if ($locked === []) {
            return [];
        }

        $unlocked = [];
        // Повторяем проход: награда за достижение может поднять уровень и открыть достижение «уровня»
        for ($pass = 0; $pass < 3; $pass++) {
            $metrics = $this->metrics($userId, Clock::today($user['timezone']));
            $progress = false;

            foreach ($locked as $i => $achievement) {
                if ($metrics[$achievement['condition_type']] < (int) $achievement['condition_value']) {
                    continue;
                }
                unset($locked[$i]);

                if (!$this->achievements->unlock($userId, (int) $achievement['id'])) {
                    continue; // уже выдано параллельным запросом
                }
                $progress = true;

                if ((int) $achievement['xp_reward'] > 0) {
                    $this->xp->grant($userId, (int) $achievement['xp_reward'], 'achievement', "achievement:{$achievement['id']}", 'Достижение: ' . $achievement['title']);
                }
                if ($user['notify_achievements']) {
                    $this->notifications->create(
                        $userId,
                        'achievement',
                        'Новое достижение: «' . $achievement['title'] . '»',
                        $achievement['description'] . ($achievement['xp_reward'] > 0 ? " +{$achievement['xp_reward']} XP." : ''),
                        ['achievement_id' => (int) $achievement['id'], 'icon' => $achievement['icon']],
                        "achievement:{$achievement['id']}"
                    );
                }
                $achievement['unlocked_at'] = gmdate('Y-m-d H:i:s');
                $unlocked[] = $achievement;
            }

            if (!$progress || $locked === []) {
                break;
            }
        }

        return $unlocked;
    }

    /** Пересчитывает кэш XP/уровня в users (источник истины — xp_transactions). */
    private function recalculate(int $userId, array $before, bool $notify = true): array
    {
        $xp = $this->xp->total($userId);
        $level = self::levelForXp($xp);
        $this->users->updateXp($userId, $xp, $level);

        if ($notify && $level > (int) $before['level'] && $before['notify_achievements']) {
            $this->notifications->create(
                $userId,
                'level_up',
                "Уровень {$level}",
                'Вы набрали ' . $xp . ' XP. До следующего уровня — ' . (self::thresholdForLevel($level + 1) - $xp) . ' XP.',
                ['level' => $level],
                "level:{$level}"
            );
        }

        return ['xp' => $xp, 'level' => $level];
    }
}

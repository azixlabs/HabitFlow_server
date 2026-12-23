<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class LoginAttempt extends Model
{
    public function record(string $ip, string $email, string $action, bool $success): void
    {
        $this->execute(
            'INSERT INTO login_attempts (ip_address, email, action, success, attempted_at)
             VALUES (:ip, :email, :action, :success, UTC_TIMESTAMP())',
            [':ip' => $ip, ':email' => $email, ':action' => $action, ':success' => (int) $success]
        );
    }

    /** Количество неудачных попыток для пары IP + email за последние N минут. */
    public function recentFailures(string $ip, string $email, int $minutes): int
    {
        return (int) $this->fetchValue(
            "SELECT COUNT(*) FROM login_attempts
             WHERE action = 'login' AND success = 0
               AND (ip_address = :ip AND email = :email)
               AND attempted_at > UTC_TIMESTAMP() - INTERVAL :m MINUTE",
            [':ip' => $ip, ':email' => $email, ':m' => $minutes]
        );
    }

    /** Общее число неудачных попыток с одного IP (защита от перебора разных email). */
    public function recentFailuresByIp(string $ip, int $minutes): int
    {
        return (int) $this->fetchValue(
            "SELECT COUNT(*) FROM login_attempts
             WHERE action = 'login' AND success = 0 AND ip_address = :ip
               AND attempted_at > UTC_TIMESTAMP() - INTERVAL :m MINUTE",
            [':ip' => $ip, ':m' => $minutes]
        );
    }

    public function recentRegistrations(string $ip, int $minutes): int
    {
        return (int) $this->fetchValue(
            "SELECT COUNT(*) FROM login_attempts
             WHERE action = 'register' AND ip_address = :ip
               AND attempted_at > UTC_TIMESTAMP() - INTERVAL :m MINUTE",
            [':ip' => $ip, ':m' => $minutes]
        );
    }

    /** Секунд до разблокировки: момент самой старой неудачи в окне + длина окна. */
    public function secondsUntilUnlock(string $ip, string $email, int $minutes): int
    {
        $oldest = $this->fetchValue(
            "SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), MIN(attempted_at) + INTERVAL :m MINUTE)
             FROM login_attempts
             WHERE action = 'login' AND success = 0 AND ip_address = :ip AND email = :email
               AND attempted_at > UTC_TIMESTAMP() - INTERVAL :m2 MINUTE",
            [':ip' => $ip, ':email' => $email, ':m' => $minutes, ':m2' => $minutes]
        );
        return max(1, (int) $oldest);
    }

    public function clearFailures(string $ip, string $email): void
    {
        $this->execute(
            "DELETE FROM login_attempts WHERE action = 'login' AND success = 0 AND ip_address = :ip AND email = :email",
            [':ip' => $ip, ':email' => $email]
        );
    }
}

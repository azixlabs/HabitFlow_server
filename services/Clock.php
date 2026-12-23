<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Работа с датами в часовом поясе пользователя.
 * Все «календарные» даты (log_date, start_date) хранятся как DATE в локальном
 * времени пользователя, поэтому «сегодня» всегда вычисляется по его часовому поясу.
 */
final class Clock
{
    public static function now(string $timezone): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone($timezone));
    }

    public static function today(string $timezone): string
    {
        return self::now($timezone)->format('Y-m-d');
    }

    public static function addDays(string $date, int $days): string
    {
        return (new DateTimeImmutable($date))->modify(sprintf('%+d day', $days))->format('Y-m-d');
    }

    /** ISO-номер дня недели: 1 = понедельник … 7 = воскресенье. */
    public static function weekday(string $date): int
    {
        return (int) (new DateTimeImmutable($date))->format('N');
    }

    public static function mondayOf(string $date): string
    {
        return self::addDays($date, 1 - self::weekday($date));
    }

    public static function sundayOf(string $date): string
    {
        return self::addDays($date, 7 - self::weekday($date));
    }

    public static function diffDays(string $from, string $to): int
    {
        return (int) (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->format('%r%a');
    }

    /** Генератор дат от $from до $to включительно. */
    public static function range(string $from, string $to): \Generator
    {
        for ($d = $from; $d <= $to; $d = self::addDays($d, 1)) {
            yield $d;
        }
    }

    /** Переводит DATETIME из БД (UTC) в локальную дату пользователя. */
    public static function localDate(string $utcDateTime, string $timezone): string
    {
        return (new DateTimeImmutable($utcDateTime, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone($timezone))
            ->format('Y-m-d');
    }

    public static function min(string ...$dates): string
    {
        return min($dates);
    }
}

<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;

/**
 * Единственное подключение PDO на запрос (паттерн Singleton).
 * Все запросы к БД выполняются через подготовленные выражения (prepared statements),
 * эмуляция отключена — параметры передаются на сервер MySQL отдельно от SQL.
 */
final class Database
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $c = Config::get('database');
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $c['host'],
                $c['port'],
                $c['database'],
                $c['charset']
            );

            try {
                self::$pdo = new PDO($dsn, $c['username'], $c['password'], [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                    PDO::ATTR_STRINGIFY_FETCHES  => false,
                ]);
                // Все DATETIME в БД хранятся в UTC
                self::$pdo->exec("SET time_zone = '+00:00'");
            } catch (PDOException $e) {
                throw new HttpException(503, 'DATABASE_UNAVAILABLE', 'База данных недоступна. Попробуйте позже.');
            }
        }

        return self::$pdo;
    }

    /** Выполняет функцию в транзакции; при исключении изменения откатываются. */
    public static function transaction(callable $callback): mixed
    {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) {
            return $callback($pdo);
        }

        $pdo->beginTransaction();
        try {
            $result = $callback($pdo);
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}

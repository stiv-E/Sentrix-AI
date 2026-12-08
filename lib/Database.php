<?php

declare(strict_types=1);

final class SentrixDatabase
{
    public static function connect(array $config): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            $config['host'],
            $config['port'],
            $config['name'],
            $config['charset']
        );

        try {
            $pdo = new PDO($dsn, $config['user'], $config['pass'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (PDOException $exception) {
            error_log('SENTRIX database connection failed: ' . $exception->getMessage());
            throw new RuntimeException(
                'The database is unavailable.',
                0,
                $exception
            );
        }

        return $pdo;
    }

    public static function prepare(PDO $pdo, string $sql, array $parameters = []): PDOStatement
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($parameters);
        return $statement;
    }

    public static function fetchOne(PDO $pdo, string $sql, array $parameters = []): ?array
    {
        $result = self::prepare($pdo, $sql, $parameters)->fetch();
        return $result === false ? null : $result;
    }

    public static function fetchAll(PDO $pdo, string $sql, array $parameters = []): array
    {
        return self::prepare($pdo, $sql, $parameters)->fetchAll();
    }
}

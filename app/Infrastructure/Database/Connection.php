<?php

declare(strict_types=1);

namespace EducationERP\Infrastructure\Database;

use PDO;
use PDOException;
use InvalidArgumentException;

final class Connection
{
    /**
     * @param array<string, mixed>|null $connectionConfig
     */
    public static function connect(?array $connectionConfig = null): PDO
    {
        $connectionConfig ??= config('database.connections.' . config('database.default'));

        if (!is_array($connectionConfig)) {
            throw new InvalidArgumentException('The selected database connection is not configured.');
        }

        foreach (['host', 'port', 'database', 'username', 'charset'] as $required) {
            if (!isset($connectionConfig[$required]) || $connectionConfig[$required] === '') {
                throw new InvalidArgumentException(sprintf('Database configuration "%s" is required.', $required));
            }
        }

        $driver = (string) ($connectionConfig['driver'] ?? 'mysql');

        if ($driver !== 'mysql') {
            throw new InvalidArgumentException('Only the MariaDB/MySQL PDO driver is supported.');
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $connectionConfig['host'],
            (int) $connectionConfig['port'],
            $connectionConfig['database'],
            $connectionConfig['charset']
        );

        $options = $connectionConfig['options'] ?? [];
        $options[PDO::ATTR_ERRMODE] = PDO::ERRMODE_EXCEPTION;
        $options[PDO::ATTR_DEFAULT_FETCH_MODE] = PDO::FETCH_ASSOC;
        $options[PDO::ATTR_EMULATE_PREPARES] = false;
        $options[PDO::ATTR_PERSISTENT] = false;

        try {
            $pdo = new PDO(
                $dsn,
                (string) $connectionConfig['username'],
                (string) ($connectionConfig['password'] ?? ''),
                $options
            );
            $pdo->exec("SET time_zone = '+00:00'");

            return $pdo;
        } catch (PDOException $exception) {
            throw new DatabaseConnectionException(
                'Unable to connect to the configured database. Check server availability and private environment settings.',
                previous: $exception
            );
        }
    }
}

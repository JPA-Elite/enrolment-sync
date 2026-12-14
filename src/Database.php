<?php

declare(strict_types=1);

namespace EnrolmentSync;

use PDO;

final class Database
{
    public static function connect(Config $config): PDO
    {
        return self::connectToDatabase($config, $config->dbName);
    }

    public static function connectToDatabase(Config $config, string $database): PDO
    {
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            $config->dbHost,
            $config->dbPort,
            $database,
        );

        $pdo = new PDO($dsn, $config->dbUser, $config->dbPassword, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        // Timestamps are stored in UTC regardless of the server default.
        $pdo->exec("SET TIME ZONE 'UTC'");

        return $pdo;
    }
}

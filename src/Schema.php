<?php

declare(strict_types=1);

namespace EnrolmentSync;

use PDO;
use RuntimeException;

final class Schema
{
    public const FILE = __DIR__ . '/../schema.sql';

    public static function create(PDO $pdo): void
    {
        $sql = file_get_contents(self::FILE);

        if ($sql === false) {
            throw new RuntimeException('Unable to read schema.sql.');
        }

        $pdo->beginTransaction();

        try {
            $pdo->exec($sql);
            $pdo->commit();
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $exception;
        }
    }

    public static function exists(PDO $pdo): bool
    {
        $statement = $pdo->query("SELECT to_regclass('public.enrolments') AS table_name");
        $result = $statement->fetch();

        return $result !== false && $result['table_name'] !== null;
    }

    public static function assertExists(PDO $pdo): void
    {
        if (!self::exists($pdo)) {
            throw new RuntimeException('Database schema is missing. Run `php bin/sync create-schema` first.');
        }
    }
}

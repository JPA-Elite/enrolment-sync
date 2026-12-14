<?php

declare(strict_types=1);

namespace EnrolmentSync;

use RuntimeException;

final readonly class Config
{
    public function __construct(
        public string $dbHost,
        public string $dbPort,
        public string $dbName,
        public string $dbUser,
        public string $dbPassword,
        public string $storageDir,
        public string $appTimezone = 'Pacific/Auckland',
        public int $uploadMaxBytes = 67_108_864,
    ) {
    }

    /**
     * Configuration comes from environment variables only; credentials are
     * never hard-coded. DATABASE_URL takes precedence over the DB_* variables.
     */
    public static function fromEnvironment(): self
    {
        $databaseUrl = self::env('DATABASE_URL');

        if ($databaseUrl !== null) {
            $parts = parse_url($databaseUrl);

            if ($parts === false || !isset($parts['host'])) {
                throw new RuntimeException('DATABASE_URL is not a valid database URL.');
            }

            $path = $parts['path'] ?? '';
            $dbName = ltrim($path, '/');

            if ($dbName === '') {
                throw new RuntimeException('DATABASE_URL must include a database name.');
            }

            $dbHost = $parts['host'];
            $dbPort = (string) ($parts['port'] ?? self::env('DB_PORT') ?? '5432');
            $dbUser = isset($parts['user'])
                ? rawurldecode($parts['user'])
                : self::required('DB_USER');
            $dbPassword = isset($parts['pass'])
                ? rawurldecode($parts['pass'])
                : self::required('DB_PASSWORD');
        } else {
            $dbHost = self::required('DB_HOST');
            $dbPort = self::env('DB_PORT') ?? '5432';
            $dbName = self::required('DB_NAME');
            $dbUser = self::required('DB_USER');
            $dbPassword = self::required('DB_PASSWORD');
        }

        $storageDir = self::env('STORAGE_DIR') ?? dirname(__DIR__) . '/storage';
        $appTimezone = self::env('APP_TIMEZONE') ?? 'Pacific/Auckland';
        $uploadMaxBytes = (int) (self::env('MAX_UPLOAD_BYTES') ?? '67108864');

        if ($uploadMaxBytes <= 0) {
            throw new RuntimeException('MAX_UPLOAD_BYTES must be a positive integer.');
        }

        try {
            new \DateTimeZone($appTimezone);
        } catch (\Exception) {
            throw new RuntimeException(sprintf('APP_TIMEZONE "%s" is not a valid timezone.', $appTimezone));
        }

        return new self(
            dbHost: $dbHost,
            dbPort: $dbPort,
            dbName: $dbName,
            dbUser: $dbUser,
            dbPassword: $dbPassword,
            storageDir: rtrim($storageDir, '/\\'),
            appTimezone: $appTimezone,
            uploadMaxBytes: $uploadMaxBytes,
        );
    }

    public function importsDir(): string
    {
        return $this->storageDir . DIRECTORY_SEPARATOR . 'imports';
    }

    public function mcpDir(): string
    {
        return $this->storageDir . DIRECTORY_SEPARATOR . 'mcp';
    }

    public function ensureStorageDirectories(): void
    {
        foreach ([$this->storageDir, $this->importsDir(), $this->mcpDir()] as $directory) {
            if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
                throw new RuntimeException(sprintf('Unable to create storage directory "%s".', $directory));
            }
        }
    }

    private static function env(string $name): ?string
    {
        $value = getenv($name);

        if ($value === false || trim($value) === '') {
            return null;
        }

        return $value;
    }

    private static function required(string $name): string
    {
        $value = self::env($name);

        if ($value === null) {
            throw new RuntimeException(sprintf(
                'Missing required environment variable %s. See README.md for configuration.',
                $name,
            ));
        }

        return $value;
    }
}

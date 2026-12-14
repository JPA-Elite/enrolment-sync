<?php

declare(strict_types=1);

namespace EnrolmentSync\Batch;

use PDO;

final class BatchRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<string, mixed> $summary
     */
    public function create(
        string $token,
        string $filename,
        string $sourcePath,
        string $previewPath,
        string $sha256,
        array $summary,
    ): void {
        $statement = $this->pdo->prepare(<<<'SQL'
            INSERT INTO import_batches (
                token, filename, source_path, preview_path, file_sha256, status, summary
            ) VALUES (?, ?, ?, ?, ?, 'previewed', ?::jsonb)
            SQL);

        $statement->execute([
            $token,
            $filename,
            $sourcePath,
            $previewPath,
            $sha256,
            $this->encode($summary),
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $token): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM import_batches WHERE token = ?');
        $statement->execute([$token]);
        $row = $statement->fetch();

        if ($row === false) {
            return null;
        }

        $row['summary'] = $this->decode($row['summary']);
        $row['apply_summary'] = $this->decode($row['apply_summary']);

        return $row;
    }

    /**
     * @param array<string, mixed> $summary
     */
    public function markApplied(string $token, array $summary): void
    {
        $statement = $this->pdo->prepare(<<<'SQL'
            UPDATE import_batches
            SET status = 'applied',
                applied_at = now(),
                apply_summary = ?::jsonb,
                error = NULL
            WHERE token = ?
            SQL);

        $statement->execute([$this->encode($summary), $token]);
    }

    public function recordError(string $token, string $message): void
    {
        $statement = $this->pdo->prepare('UPDATE import_batches SET error = ? WHERE token = ?');
        $statement->execute([mb_substr($message, 0, 2000), $token]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(mixed $value): ?array
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string, mixed> $value
     */
    private function encode(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}

<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;
use DateTimeZone;
use EnrolmentSync\Config;
use EnrolmentSync\Schema;
use PDO;
use Throwable;

/**
 * The single import core used by the CLI, HTTP API and MCP server.
 *
 * Classification is done with set-based SQL against a session-local temporary
 * table. No preview state is held in PHP memory, so a 200k-row file can be
 * processed with memory_limit=128M.
 */
final class ImportService
{
    private const INSERT_BATCH_SIZE = 500;
    private const FETCH_BATCH_SIZE = 500;

    private const VALID_ACTIONS = ['create', 'update', 'unchanged', 'skip', 'conflict'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly Config $config,
    ) {
    }

    /**
     * Classifies a file without changing persistent data. The transaction is
     * always rolled back; the only writes go to session-local temporary tables.
     *
     * PostgreSQL forbids even temporary-table DDL in a read-only transaction,
     * so the isolation comes from the rollback rather than SET TRANSACTION
     * READ ONLY.
     *
     * @param callable(array<string, mixed>): void $onRow
     * @return array<string, mixed>
     */
    public function preview(string $path, callable $onRow): array
    {
        $this->pdo->beginTransaction();

        try {
            $this->stageAndClassify($path);
            $summary = $this->summary();
            $this->streamRows($onRow);
            $this->pdo->rollBack();

            return $summary;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $exception;
        }
    }

    /**
     * Applies the file. A transaction-scoped advisory lock serialises imports
     * from all entry points, and the transaction makes the whole import atomic.
     *
     * @param callable(array<string, mixed>): void|null $onRow
     * @return array<string, mixed>
     */
    public function apply(string $path, ?callable $onRow = null): array
    {
        $this->pdo->beginTransaction();

        try {
            $lock = $this->pdo->prepare('SELECT pg_advisory_xact_lock(hashtext(?))');
            $lock->execute(['enrolment-sync-import']);

            $this->stageAndClassify($path);
            $summary = $this->summary();

            if ($onRow !== null) {
                $this->streamRows($onRow);
            }

            $this->applyChanges();
            $this->pdo->commit();

            return $summary;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $exception;
        }
    }

    private function stageAndClassify(string $path): void
    {
        Schema::assertExists($this->pdo);
        // pg_temp qualification means a real table called _rows can never be
        // touched, even if one exists outside the temporary schema.
        $this->pdo->exec('DROP TABLE IF EXISTS pg_temp._rows');
        $this->pdo->exec(<<<'SQL'
            CREATE TEMP TABLE _rows (
                line_no INTEGER PRIMARY KEY,
                email TEXT,
                first_name TEXT,
                last_name TEXT,
                course_code TEXT,
                role TEXT,
                starts_at TIMESTAMPTZ,
                ends_at TIMESTAMPTZ,
                status TEXT,
                source_updated_at TIMESTAMPTZ,
                valid BOOLEAN NOT NULL DEFAULT FALSE,
                action TEXT NOT NULL DEFAULT 'skip',
                reason TEXT NOT NULL DEFAULT 'missing_field',
                message TEXT NOT NULL DEFAULT '',
                CONSTRAINT _rows_action_check CHECK (action IN ('create', 'update', 'unchanged', 'skip', 'conflict')),
                CONSTRAINT _rows_reason_check CHECK (reason IN (
                    'ok', 'invalid_email', 'missing_field', 'bad_date', 'ends_before_start',
                    'role_conflict_in_file', 'stale_source', 'duplicate_in_file'
                ))
            ) ON COMMIT DROP
            SQL);

        $validator = new RowValidator(new DateTimeZone($this->config->appTimezone));
        $csv = new CsvFile($path);
        $csv->open();

        try {
            $buffer = [];

            foreach ($csv->rows() as $raw) {
                $result = $validator->validate(
                    $raw['fields'],
                    $raw['line'],
                    $raw['malformed'],
                    $raw['malformed_reason'],
                );

                if ($result->valid) {
                    $row = $result->row;

                    if ($row === null) {
                        throw new ImportException('Validator returned a valid result without a row.');
                    }

                    $buffer[] = [
                        $row->line,
                        $row->email,
                        $row->firstName,
                        $row->lastName,
                        $row->courseCode,
                        $row->role,
                        $this->formatForStorage($row->startsAt),
                        $this->formatForStorage($row->endsAt),
                        $row->status,
                        $this->formatForStorage($row->sourceUpdatedAt),
                        true,
                        'skip',
                        'ok',
                        '',
                    ];
                } else {
                    $buffer[] = [
                        $raw['line'],
                        $this->nullable(ValueNormalizer::email($raw['fields']['email'] ?? '')),
                        $this->nullable(trim($raw['fields']['first_name'] ?? '')),
                        $this->nullable(trim($raw['fields']['last_name'] ?? '')),
                        $this->nullable(trim($raw['fields']['course_code'] ?? '')),
                        $this->nullable(ValueNormalizer::enum($raw['fields']['role'] ?? '')),
                        null,
                        null,
                        $this->nullable(ValueNormalizer::enum($raw['fields']['status'] ?? '')),
                        null,
                        false,
                        'skip',
                        $result->reason,
                        $result->message,
                    ];
                }

                if (count($buffer) >= self::INSERT_BATCH_SIZE) {
                    $this->insertBatch($buffer);
                    $buffer = [];
                }
            }

            if ($buffer !== []) {
                $this->insertBatch($buffer);
            }
        } finally {
            $csv->close();
        }

        $this->pdo->exec('CREATE INDEX ON _rows (email, course_code)');
        $this->pdo->exec('CREATE INDEX ON _rows (valid, reason)');
        $this->classify();
    }

    /**
     * @param array<int, array<int, mixed>> $rows
     */
    private function insertBatch(array $rows): void
    {
        $columns = 14;
        $rowPlaceholder = '(' . implode(', ', array_fill(0, $columns, '?')) . ')';
        $sql = 'INSERT INTO _rows (line_no, email, first_name, last_name, course_code, role, '
            . 'starts_at, ends_at, status, source_updated_at, valid, action, reason, message) VALUES '
            . implode(', ', array_fill(0, count($rows), $rowPlaceholder));

        $statement = $this->pdo->prepare($sql);
        $parameter = 1;

        foreach ($rows as $row) {
            foreach ($row as $value) {
                if ($value === null) {
                    $statement->bindValue($parameter++, null, PDO::PARAM_NULL);
                } elseif (is_bool($value)) {
                    $statement->bindValue($parameter++, $value, PDO::PARAM_BOOL);
                } else {
                    $statement->bindValue($parameter++, (string) $value, PDO::PARAM_STR);
                }
            }
        }

        $statement->execute();
    }

    private function classify(): void
    {
        // 1. A person may not have different roles for the same course in one file.
        $this->pdo->exec(<<<'SQL'
            UPDATE _rows AS r
            SET action = 'conflict',
                reason = 'role_conflict_in_file',
                message = 'This email has multiple roles for the same course in this file.'
            FROM (
                SELECT email, course_code
                FROM _rows
                WHERE valid
                GROUP BY email, course_code
                HAVING COUNT(DISTINCT role) > 1
            ) AS conflicting
            WHERE r.valid
              AND r.email = conflicting.email
              AND r.course_code = conflicting.course_code
            SQL);

        // 2. Within each email/course/role group, the first valid row wins.
        $this->pdo->exec(<<<'SQL'
            WITH ranked AS (
                SELECT
                    line_no,
                    ROW_NUMBER() OVER (
                        PARTITION BY email, course_code, role
                        ORDER BY line_no
                    ) AS row_number,
                    FIRST_VALUE(source_updated_at) OVER (
                        PARTITION BY email, course_code, role
                        ORDER BY line_no
                    ) AS first_source_updated_at
                FROM _rows
                WHERE valid AND reason = 'ok'
            )
            UPDATE _rows AS r
            SET action = 'skip',
                reason = CASE
                    WHEN r.source_updated_at < ranked.first_source_updated_at THEN 'stale_source'
                    ELSE 'duplicate_in_file'
                END,
                message = CASE
                    WHEN r.source_updated_at < ranked.first_source_updated_at
                        THEN 'A later duplicate has an older source_updated_at than the first occurrence.'
                    ELSE 'Duplicate email, course and role; the first occurrence wins.'
                END
            FROM ranked
            WHERE r.line_no = ranked.line_no
              AND ranked.row_number > 1
            SQL);

        // 3. Everything left that is valid becomes a candidate create.
        $this->pdo->exec(<<<'SQL'
            UPDATE _rows
            SET action = 'create', reason = 'ok', message = ''
            WHERE valid AND reason = 'ok'
            SQL);

        // 4. Compare candidates with stored enrolments. A stored record wins
        //    only when its source_updated_at is strictly newer.
        $this->pdo->exec(<<<'SQL'
            UPDATE _rows AS r
            SET action = CASE
                    WHEN r.source_updated_at < e.source_updated_at THEN 'skip'
                    WHEN r.source_updated_at = e.source_updated_at
                         AND r.role = e.role
                         AND r.starts_at = e.starts_at
                         AND r.ends_at = e.ends_at
                         AND r.status = e.status
                         AND r.first_name = p.first_name
                         AND r.last_name = p.last_name
                        THEN 'unchanged'
                    ELSE 'update'
                END,
                reason = CASE
                    WHEN r.source_updated_at < e.source_updated_at THEN 'stale_source'
                    ELSE 'ok'
                END,
                message = CASE
                    WHEN r.source_updated_at < e.source_updated_at
                        THEN 'Stored record has a newer source_updated_at; stored data is kept.'
                    ELSE ''
                END
            FROM people AS p
            INNER JOIN enrolments AS e ON e.person_id = p.id
            WHERE r.action = 'create'
              AND r.reason = 'ok'
              AND r.email = p.email
              AND r.course_code = e.course_code
            SQL);
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(): array
    {
        $byAction = array_fill_keys(self::VALID_ACTIONS, 0);
        $byReason = [];
        $counts = [];

        $statement = $this->pdo->query(<<<'SQL'
            SELECT action, reason, COUNT(*) AS row_count
            FROM _rows
            GROUP BY action, reason
            SQL);

        while (($row = $statement->fetch()) !== false) {
            $count = (int) $row['row_count'];
            $byAction[$row['action']] += $count;
            $byReason[$row['reason']] = ($byReason[$row['reason']] ?? 0) + $count;
            $counts[] = [
                'action' => $row['action'],
                'reason' => $row['reason'],
                'count' => $count,
            ];
        }

        $actionOrder = array_flip(self::VALID_ACTIONS);
        usort($counts, static function (array $left, array $right) use ($actionOrder): int {
            $actionComparison = ($actionOrder[$left['action']] ?? 99) <=> ($actionOrder[$right['action']] ?? 99);

            if ($actionComparison !== 0) {
                return $actionComparison;
            }

            return strcmp($left['reason'], $right['reason']);
        });

        ksort($byReason);

        return [
            'total' => array_sum($byAction),
            'by_action' => $byAction,
            'by_reason' => $byReason,
            'counts' => $counts,
        ];
    }

    /**
     * @param callable(array<string, mixed>): void $onRow
     */
    private function streamRows(callable $onRow): void
    {
        $this->pdo->exec(<<<'SQL'
            DECLARE preview_rows NO SCROLL CURSOR FOR
            SELECT line_no, email, first_name, last_name, course_code, role,
                   starts_at, ends_at, status, source_updated_at, action, reason, message
            FROM _rows
            ORDER BY line_no
            SQL);

        try {
            while (true) {
                $statement = $this->pdo->query(sprintf('FETCH FORWARD %d FROM preview_rows', self::FETCH_BATCH_SIZE));
                $rows = $statement->fetchAll();

                if ($rows === []) {
                    break;
                }

                foreach ($rows as $row) {
                    $onRow($this->formatResultRow($row));
                }
            }
        } finally {
            try {
                $this->pdo->exec('CLOSE preview_rows');
            } catch (Throwable) {
                // The transaction may already be aborted; PostgreSQL will
                // close the cursor at the end of the transaction anyway.
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatResultRow(array $row): array
    {
        return [
            'line' => (int) $row['line_no'],
            'action' => $row['action'],
            'reason' => $row['reason'],
            'message' => $row['message'],
            'email' => $row['email'],
            'first_name' => $row['first_name'],
            'last_name' => $row['last_name'],
            'course_code' => $row['course_code'],
            'role' => $row['role'],
            'starts_at' => $this->formatForApi($row['starts_at']),
            'ends_at' => $this->formatForApi($row['ends_at']),
            'status' => $row['status'],
            'source_updated_at' => $this->formatForApi($row['source_updated_at']),
        ];
    }

    private function applyChanges(): void
    {
        $this->pdo->exec(<<<'SQL'
            INSERT INTO courses (code)
            SELECT DISTINCT course_code
            FROM _rows
            WHERE action IN ('create', 'update')
            ON CONFLICT (code) DO NOTHING
            SQL);

        // Display names are per person. The newest accepted row for a person
        // wins; an older file row never overwrites a newer stored name.
        $this->pdo->exec(<<<'SQL'
            WITH name_rows AS (
                SELECT DISTINCT ON (email)
                    email, first_name, last_name, source_updated_at
                FROM _rows
                WHERE action IN ('create', 'update', 'unchanged')
                ORDER BY email, source_updated_at DESC, line_no ASC
            )
            INSERT INTO people (email, first_name, last_name, name_source_updated_at)
            SELECT email, first_name, last_name, source_updated_at
            FROM name_rows
            ON CONFLICT (email) DO UPDATE
            SET first_name = EXCLUDED.first_name,
                last_name = EXCLUDED.last_name,
                name_source_updated_at = EXCLUDED.name_source_updated_at,
                updated_at = now()
            WHERE people.name_source_updated_at IS NULL
               OR EXCLUDED.name_source_updated_at > people.name_source_updated_at
               OR (
                   EXCLUDED.name_source_updated_at = people.name_source_updated_at
                   AND (
                       people.first_name IS DISTINCT FROM EXCLUDED.first_name
                       OR people.last_name IS DISTINCT FROM EXCLUDED.last_name
                   )
               )
            SQL);

        $this->pdo->exec(<<<'SQL'
            INSERT INTO enrolments (
                person_id, course_code, role, starts_at, ends_at, status, source_updated_at
            )
            SELECT
                p.id, r.course_code, r.role, r.starts_at, r.ends_at, r.status, r.source_updated_at
            FROM _rows AS r
            INNER JOIN people AS p ON p.email = r.email
            WHERE r.action IN ('create', 'update')
            ON CONFLICT (person_id, course_code) DO UPDATE
            SET role = EXCLUDED.role,
                starts_at = EXCLUDED.starts_at,
                ends_at = EXCLUDED.ends_at,
                status = EXCLUDED.status,
                source_updated_at = EXCLUDED.source_updated_at,
                updated_at = now()
            WHERE EXCLUDED.source_updated_at >= enrolments.source_updated_at
            SQL);
    }

    private function formatForStorage(DateTimeImmutable $date): string
    {
        return $date->format('Y-m-d\TH:i:s.uP');
    }

    private function formatForApi(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $date = new DateTimeImmutable((string) $value);
        $date = $date->setTimezone(new DateTimeZone('UTC'));

        return $date->format('Y-m-d\TH:i:s\Z');
    }

    private function nullable(string $value): ?string
    {
        return $value === '' ? null : $value;
    }
}

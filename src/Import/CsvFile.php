<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use Generator;

/**
 * Streaming RFC-4180 CSV reader with tolerant header handling.
 *
 * Only one record is held in memory at a time, which is what allows the
 * importer to work within PHP's 128M memory limit for 200k+ row files.
 */
final class CsvFile
{
    public const REQUIRED_COLUMNS = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
    ];

    /** @var resource|null */
    private $handle = null;

    /** @var array<string, int> */
    private array $columnIndexes = [];

    private string $delimiter = ',';
    private int $headerCount = 0;
    private int $dataRowNumber = 0;

    public function __construct(private readonly string $path)
    {
    }

    public function open(): void
    {
        if (!is_file($this->path)) {
            throw new ImportException(sprintf('File not found: %s', $this->path));
        }

        if (!is_readable($this->path)) {
            throw new ImportException(sprintf('File is not readable: %s', $this->path));
        }

        $handle = @fopen($this->path, 'rb');

        if ($handle === false) {
            throw new ImportException(sprintf('Unable to open file: %s', $this->path));
        }

        $this->handle = $handle;

        try {
            $this->delimiter = $this->detectDelimiter();
        } catch (\Throwable $exception) {
            $this->close();
            throw $exception;
        }

        rewind($this->handle);

        $header = fgetcsv($this->handle, 0, $this->delimiter, '"', '');

        if (!is_array($header) || $header === [null]) {
            $this->close();
            throw new ImportException('The CSV file is empty or its header row cannot be parsed.');
        }

        $this->headerCount = count($header);
        $seen = [];

        foreach ($header as $index => $rawName) {
            $name = $this->normalizeHeaderName((string) $rawName);

            if ($name === '') {
                continue;
            }

            if (isset($seen[$name])) {
                $this->close();
                throw new ImportException(sprintf('Duplicate CSV header: %s', $name));
            }

            $seen[$name] = true;
            $this->columnIndexes[$name] = $index;
        }

        $missing = array_values(array_filter(
            self::REQUIRED_COLUMNS,
            fn (string $column): bool => !isset($this->columnIndexes[$column]),
        ));

        if ($missing !== []) {
            $this->close();
            throw new ImportException(sprintf(
                'CSV is missing required column(s): %s',
                implode(', ', $missing),
            ));
        }
    }

    public function delimiter(): string
    {
        return $this->delimiter;
    }

    /**
     * @return Generator<int, array{line: int, fields: array<string, string>, malformed: bool, malformed_reason: string}>
     */
    public function rows(): Generator
    {
        if ($this->handle === null) {
            throw new ImportException('CSV file has not been opened.');
        }

        while (($record = fgetcsv($this->handle, 0, $this->delimiter, '"', '')) !== false) {
            $this->dataRowNumber++;
            $malformed = false;
            $malformedReason = '';

            if ($record === [null]) {
                $record = [''];
            }

            $record = array_map(
                static fn ($value): string => $value === null ? '' : (string) $value,
                $record,
            );

            if (count($record) > $this->headerCount) {
                $malformed = true;
                $malformedReason = sprintf(
                    'Row has too many fields: %d were found but the header has %d.',
                    count($record),
                    $this->headerCount,
                );
            }

            $fields = [];

            foreach ($this->columnIndexes as $name => $index) {
                $fields[$name] = $record[$index] ?? '';
            }

            yield [
                'line' => $this->dataRowNumber,
                'fields' => $fields,
                'malformed' => $malformed,
                'malformed_reason' => $malformedReason,
            ];
        }
    }

    public function close(): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }

        $this->handle = null;
    }

    private function detectDelimiter(): string
    {
        $firstLine = fgets($this->handle);

        if ($firstLine === false) {
            throw new ImportException('The CSV file is empty.');
        }

        $firstLine = $this->stripByteOrderMark($firstLine);

        $candidates = [',' => 0, ';' => 0, "\t" => 0];

        foreach ($candidates as $delimiter => $_) {
            $candidates[$delimiter] = substr_count($firstLine, $delimiter);
        }

        arsort($candidates);
        $delimiter = (string) array_key_first($candidates);

        return $candidates[$delimiter] > 0 ? $delimiter : ',';
    }

    private function normalizeHeaderName(string $name): string
    {
        $name = $this->stripByteOrderMark($name);
        $name = mb_strtolower(trim($name), 'UTF-8');
        $name = preg_replace('/[\s\-]+/u', '_', $name) ?? $name;

        return trim($name, '_');
    }

    private function stripByteOrderMark(string $value): string
    {
        if (str_starts_with($value, "\xEF\xBB\xBF")) {
            return substr($value, 3);
        }

        return $value;
    }
}

<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Batch\BatchRepository;
use EnrolmentSync\Config;
use EnrolmentSync\Database;
use EnrolmentSync\Import\ImportException;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Schema;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class Api
{
    private const ACTIONS = ['create', 'update', 'unchanged', 'skip', 'conflict'];
    private const REASONS = [
        'ok', 'invalid_email', 'missing_field', 'bad_date', 'ends_before_start',
        'role_conflict_in_file', 'stale_source', 'duplicate_in_file',
    ];

    private ?PDO $pdo = null;
    private ?BatchRepository $batches = null;

    public function __construct(private readonly Config $config)
    {
    }

    public function run(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');

        try {
            $this->dispatch();
        } catch (ApiException $exception) {
            $this->jsonError($exception->status, $exception->getMessage());
        } catch (ImportException $exception) {
            $this->jsonError(422, $exception->getMessage());
        } catch (PDOException $exception) {
            error_log('Database error: ' . $exception->getMessage());
            $this->jsonError(500, 'A database error occurred.');
        } catch (Throwable $exception) {
            error_log('API error: ' . $exception->getMessage());
            $this->jsonError(500, 'An unexpected server error occurred.');
        }
    }

    private function dispatch(): void
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

        if (!is_string($path) || $path === '') {
            $path = '/';
        }

        $path = rtrim($path, '/');

        if ($path === '') {
            $path = '/';
        }

        if ($method === 'GET' && $path === '/api/health') {
            $this->health();

            return;
        }

        if ($method === 'POST' && $path === '/api/imports') {
            $this->previewUpload();

            return;
        }

        if (preg_match('#^/api/imports/([a-f0-9]{32})$#', $path, $matches) === 1) {
            $this->assertMethod('GET');
            $this->showBatch($matches[1]);

            return;
        }

        if (preg_match('#^/api/imports/([a-f0-9]{32})/rows$#', $path, $matches) === 1) {
            $this->assertMethod('GET');
            $this->rows($matches[1]);

            return;
        }

        if (preg_match('#^/api/imports/([a-f0-9]{32})/apply$#', $path, $matches) === 1) {
            $this->assertMethod('POST');
            $this->apply($matches[1]);

            return;
        }

        if (preg_match('#^/api/imports/([a-f0-9]{32})/rejects\.csv$#', $path, $matches) === 1) {
            $this->assertMethod('GET');
            $this->rejects($matches[1]);

            return;
        }

        throw new ApiException(404, 'Not found.');
    }

    private function health(): void
    {
        try {
            $pdo = $this->pdo();
            $pdo->query('SELECT 1');
            $schema = Schema::exists($pdo);
        } catch (Throwable $exception) {
            error_log('Health check failed: ' . $exception->getMessage());
            $this->json(503, ['status' => 'error', 'database' => 'error', 'schema' => false]);

            return;
        }

        $this->json($schema ? 200 : 503, [
            'status' => $schema ? 'ok' : 'degraded',
            'database' => 'ok',
            'schema' => $schema,
        ]);
    }

    private function previewUpload(): void
    {
        $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);

        if ($contentLength > $this->config->uploadMaxBytes) {
            throw new ApiException(413, sprintf(
                'Upload is too large. The maximum size is %d MB.',
                (int) floor($this->config->uploadMaxBytes / 1_048_576),
            ));
        }

        $upload = $_FILES['file'] ?? null;

        if (!is_array($upload)) {
            throw new ApiException(400, 'Upload a CSV file using the "file" form field.');
        }

        $error = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);

        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new ApiException(413, 'Upload is too large.');
        }

        if ($error === UPLOAD_ERR_NO_FILE) {
            throw new ApiException(400, 'No file was uploaded.');
        }

        if ($error !== UPLOAD_ERR_OK) {
            throw new ApiException(400, sprintf('Upload failed with error code %d.', $error));
        }

        $size = (int) ($upload['size'] ?? 0);

        if ($size <= 0) {
            throw new ApiException(400, 'The uploaded file is empty.');
        }

        if ($size > $this->config->uploadMaxBytes) {
            throw new ApiException(413, 'Upload is too large.');
        }

        $temporary = (string) ($upload['tmp_name'] ?? '');

        if ($temporary === '' || !is_uploaded_file($temporary)) {
            throw new ApiException(400, 'The uploaded file could not be verified.');
        }

        $this->config->ensureStorageDirectories();
        $token = bin2hex(random_bytes(16));
        $uploadPath = $this->config->importsDir() . DIRECTORY_SEPARATOR . $token . '.csv';
        $previewPath = $this->config->importsDir() . DIRECTORY_SEPARATOR . $token . '.preview.jsonl';

        if (!move_uploaded_file($temporary, $uploadPath)) {
            throw new ApiException(500, 'The uploaded file could not be stored.');
        }

        $previewHandle = @fopen($previewPath, 'wb');

        if ($previewHandle === false) {
            @unlink($uploadPath);
            throw new ApiException(500, 'The preview file could not be created.');
        }

        try {
            $summary = (new ImportService($this->pdo(), $this->config))->preview(
                $uploadPath,
                static function (array $row) use ($previewHandle): void {
                    $line = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

                    if (fwrite($previewHandle, $line . "\n") === false) {
                        throw new RuntimeException('Unable to write the preview file.');
                    }
                },
            );
        } catch (Throwable $exception) {
            fclose($previewHandle);
            @unlink($uploadPath);
            @unlink($previewPath);

            throw $exception;
        }

        if (!fflush($previewHandle)) {
            fclose($previewHandle);
            @unlink($uploadPath);
            @unlink($previewPath);

            throw new ApiException(500, 'Unable to finish writing the preview file.');
        }

        fclose($previewHandle);
        $sha256 = hash_file('sha256', $uploadPath);

        if ($sha256 === false) {
            @unlink($uploadPath);
            @unlink($previewPath);

            throw new ApiException(500, 'Unable to checksum the uploaded file.');
        }

        $filename = $this->sanitizeFilename((string) ($upload['name'] ?? 'upload.csv'));

        try {
            $this->batches()->create($token, $filename, $uploadPath, $previewPath, $sha256, $summary);
        } catch (Throwable $exception) {
            @unlink($uploadPath);
            @unlink($previewPath);

            throw $exception;
        }

        $this->json(201, [
            'token' => $token,
            'filename' => $filename,
            'status' => 'previewed',
            'summary' => $summary,
        ]);
    }

    private function showBatch(string $token): void
    {
        $batch = $this->requireBatch($token);
        $this->json(200, $this->publicBatch($batch));
    }

    private function rows(string $token): void
    {
        $batch = $this->requireBatch($token);
        $previewPath = (string) $batch['preview_path'];

        if (!is_file($previewPath) || !is_readable($previewPath)) {
            throw new ApiException(410, 'The preview file is no longer available. Upload the file again.');
        }

        $actions = $this->csvFilter($this->queryString('action'), self::ACTIONS, 'action');
        $reasons = $this->csvFilter($this->queryString('reason'), self::REASONS, 'reason');
        $query = trim((string) $this->queryString('q'));

        if (mb_strlen($query) > 200) {
            throw new ApiException(400, 'The search query is too long.');
        }

        $page = max(1, (int) ($this->queryString('page') ?? '1'));
        $perPage = (int) ($this->queryString('per_page') ?? '25');
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;

        $handle = @fopen($previewPath, 'rb');

        if ($handle === false) {
            throw new ApiException(410, 'The preview file is no longer available. Upload the file again.');
        }

        $total = 0;
        $resultRows = [];
        $needle = mb_strtolower($query, 'UTF-8');

        while (($line = fgets($handle)) !== false) {
            $row = json_decode($line, true);

            if (!is_array($row)) {
                continue;
            }

            if (!$this->matchesRow($row, $actions, $reasons, $needle)) {
                continue;
            }

            if ($total >= $offset && count($resultRows) < $perPage) {
                $resultRows[] = $row;
            }

            $total++;
        }

        fclose($handle);

        $this->json(200, [
            'rows' => $resultRows,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => $total === 0 ? 0 : (int) ceil($total / $perPage),
            'summary' => $batch['summary'],
        ]);
    }

    private function apply(string $token): void
    {
        $batch = $this->requireBatch($token);

        if ($batch['status'] !== 'previewed') {
            throw new ApiException(409, sprintf('This import is already %s.', (string) $batch['status']));
        }

        $sourcePath = (string) $batch['source_path'];

        if (!is_file($sourcePath) || !is_readable($sourcePath)) {
            throw new ApiException(410, 'The uploaded file is no longer available. Upload the file again.');
        }

        $sha256 = hash_file('sha256', $sourcePath);

        if ($sha256 === false || !hash_equals((string) $batch['file_sha256'], $sha256)) {
            throw new ApiException(410, 'The uploaded file has changed since the preview. Upload it again.');
        }

        try {
            $summary = (new ImportService($this->pdo(), $this->config))->apply($sourcePath);
            $this->batches()->markApplied($token, $summary);
        } catch (Throwable $exception) {
            try {
                $this->batches()->recordError($token, $exception->getMessage());
            } catch (Throwable) {
                // Preserve the original failure.
            }

            throw $exception;
        }

        $updated = $this->requireBatch($token);
        $this->json(200, [
            'token' => $token,
            'status' => 'applied',
            'summary' => $updated['apply_summary'],
        ]);
    }

    private function rejects(string $token): void
    {
        $batch = $this->requireBatch($token);
        $previewPath = (string) $batch['preview_path'];

        if (!is_file($previewPath) || !is_readable($previewPath)) {
            throw new ApiException(410, 'The preview file is no longer available. Upload the file again.');
        }

        $handle = @fopen($previewPath, 'rb');

        if ($handle === false) {
            throw new ApiException(410, 'The preview file is no longer available. Upload the file again.');
        }

        header('Content-Type: text/csv; charset=utf-8');
        header(sprintf('Content-Disposition: attachment; filename="rejects-%s.csv"', $token));
        header('Cache-Control: no-store');

        $output = fopen('php://output', 'wb');

        if ($output === false) {
            fclose($handle);
            throw new ApiException(500, 'Unable to create the rejects file.');
        }

        fputcsv($output, [
            'line', 'action', 'reason', 'message', 'email', 'first_name', 'last_name',
            'course_code', 'role', 'starts_at', 'ends_at', 'status', 'source_updated_at',
        ], ',', '"', '');

        while (($line = fgets($handle)) !== false) {
            $row = json_decode($line, true);

            if (!is_array($row) || !in_array($row['action'] ?? null, ['skip', 'conflict'], true)) {
                continue;
            }

            fputcsv($output, [
                $row['line'] ?? '',
                $row['action'] ?? '',
                $row['reason'] ?? '',
                $row['message'] ?? '',
                $row['email'] ?? '',
                $row['first_name'] ?? '',
                $row['last_name'] ?? '',
                $row['course_code'] ?? '',
                $row['role'] ?? '',
                $row['starts_at'] ?? '',
                $row['ends_at'] ?? '',
                $row['status'] ?? '',
                $row['source_updated_at'] ?? '',
            ], ',', '"', '');
        }

        fclose($handle);
        fclose($output);
        exit;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $actions
     * @param list<string> $reasons
     */
    private function matchesRow(array $row, array $actions, array $reasons, string $needle): bool
    {
        if ($actions !== [] && !in_array($row['action'] ?? null, $actions, true)) {
            return false;
        }

        if ($reasons !== [] && !in_array($row['reason'] ?? null, $reasons, true)) {
            return false;
        }

        if ($needle === '') {
            return true;
        }

        foreach (['email', 'first_name', 'last_name', 'course_code', 'role', 'message'] as $field) {
            $value = $row[$field] ?? null;

            if (is_string($value) && str_contains(mb_strtolower($value, 'UTF-8'), $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireBatch(string $token): array
    {
        $batch = $this->batches()->find($token);

        if ($batch === null) {
            throw new ApiException(404, 'Import not found.');
        }

        return $batch;
    }

    /**
     * @param array<string, mixed> $batch
     * @return array<string, mixed>
     */
    private function publicBatch(array $batch): array
    {
        return [
            'token' => $batch['token'],
            'filename' => $batch['filename'],
            'status' => $batch['status'],
            'summary' => $batch['summary'],
            'apply_summary' => $batch['apply_summary'],
            'error' => $batch['error'],
            'created_at' => $batch['created_at'],
            'applied_at' => $batch['applied_at'],
        ];
    }

    private function assertMethod(string $expected): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $expected) {
            throw new ApiException(405, 'Method not allowed.');
        }
    }

    /**
     * @param list<string> $allowed
     * @return list<string>
     */
    private function csvFilter(?string $value, array $allowed, string $name): array
    {
        if ($value === null || trim($value) === '') {
            return [];
        }

        $values = array_values(array_unique(array_filter(
            array_map('trim', explode(',', $value)),
            static fn (string $item): bool => $item !== '',
        )));

        $invalid = array_diff($values, $allowed);

        if ($invalid !== []) {
            throw new ApiException(400, sprintf(
                'Invalid %s filter: %s.',
                $name,
                implode(', ', $invalid),
            ));
        }

        return $values;
    }

    private function queryString(string $name): ?string
    {
        $value = $_GET[$name] ?? null;

        return is_string($value) ? $value : null;
    }

    private function sanitizeFilename(string $filename): string
    {
        $filename = str_replace('\\', '/', $filename);
        $filename = basename($filename);
        $filename = preg_replace('/[\x00-\x1F\x7F]/u', '', $filename) ?? $filename;
        $filename = trim($filename);

        if ($filename === '') {
            $filename = 'upload.csv';
        }

        return mb_substr($filename, 0, 255);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function json(int $status, array $payload): void
    {
        if (headers_sent()) {
            return;
        }

        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function jsonError(int $status, string $message): void
    {
        if (headers_sent()) {
            error_log(sprintf('API error after output started: %s', $message));

            return;
        }

        $this->json($status, ['error' => $message]);
    }

    private function pdo(): PDO
    {
        if ($this->pdo === null) {
            $this->pdo = Database::connect($this->config);
        }

        return $this->pdo;
    }

    private function batches(): BatchRepository
    {
        if ($this->batches === null) {
            $this->batches = new BatchRepository($this->pdo());
        }

        return $this->batches;
    }
}

<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/autoload.php';

use EnrolmentSync\Config;
use EnrolmentSync\Database;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Schema;

$arguments = array_slice($argv, 1);
$apply = in_array('--apply', $arguments, true);
$arguments = array_values(array_filter($arguments, static fn (string $argument): bool => $argument !== '--apply'));

$rowCount = isset($arguments[0]) ? (int) $arguments[0] : 200000;
$path = $arguments[1] ?? (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'enrolment-sync-large.csv');

if ($rowCount <= 0) {
    fwrite(STDERR, "Row count must be positive.\n");
    exit(2);
}

try {
    $config = Config::fromEnvironment();
    $pdo = Database::connect($config);
    Schema::create($pdo);

    if ((int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn() > 0) {
        fwrite(STDERR, "Refusing to run against a non-empty enrolments table. Use a disposable DB_NAME.\n");
        exit(2);
    }

    fwrite(STDOUT, sprintf("Generating %d rows at %s…\n", $rowCount, $path));
    $handle = fopen($path, 'wb');

    if ($handle === false) {
        throw new RuntimeException('Unable to create the large CSV fixture.');
    }

    fputcsv($handle, [
        'email', 'first_name', 'last_name', 'course_code', 'role',
        'starts_at', 'ends_at', 'status', 'source_updated_at',
    ], ',', '"', '');

    for ($index = 1; $index <= $rowCount; $index++) {
        fputcsv($handle, [
            sprintf('user%06d@example.com', $index),
            'Load',
            sprintf('Test%06d', $index),
            sprintf('C%03d', $index % 120),
            ['student', 'teacher', 'assistant'][$index % 3],
            '2026-03-01T09:00:00',
            '2026-11-01T17:00:00',
            $index % 7 === 0 ? 'suspended' : 'active',
            '2026-02-01T08:00:00',
        ], ',', '"', '');
    }

    fclose($handle);

    $service = new ImportService($pdo, $config);

    fwrite(STDOUT, "Previewing…\n");
    $started = microtime(true);
    $seen = 0;
    $summary = $service->preview($path, static function (array $row) use (&$seen): void {
        $seen++;

        if ($seen % 50000 === 0) {
            fwrite(STDERR, sprintf("  %d rows streamed\n", $seen));
        }
    });
    $previewSeconds = microtime(true) - $started;

    if ($seen !== $rowCount) {
        throw new RuntimeException(sprintf('Expected %d preview rows, got %d.', $rowCount, $seen));
    }

    if (($summary['by_action']['create'] ?? 0) !== $rowCount) {
        throw new RuntimeException('Every generated row should classify as create on an empty database.');
    }

    if ($apply) {
        fwrite(STDOUT, "Applying…\n");
        $started = microtime(true);
        $service->apply($path);
        $applySeconds = microtime(true) - $started;

        fwrite(STDOUT, "Previewing again after apply…\n");
        $second = $service->preview($path, static function (): void {
        });

        if (($second['by_action']['unchanged'] ?? 0) !== $rowCount) {
            throw new RuntimeException(sprintf(
                'Expected %d unchanged rows after re-import, got %d.',
                $rowCount,
                $second['by_action']['unchanged'] ?? 0,
            ));
        }
    }

    $peak = memory_get_peak_usage(true);
    $limit = 128 * 1024 * 1024;

    if ($peak > $limit) {
        throw new RuntimeException(sprintf('Peak memory %d bytes exceeded the 128M limit.', $peak));
    }

    fwrite(STDOUT, json_encode([
        'rows' => $rowCount,
        'preview_seconds' => round($previewSeconds, 2),
        'apply_seconds' => $apply ? round($applySeconds, 2) : null,
        'peak_memory_bytes' => $peak,
        'peak_memory_mb' => round($peak / 1048576, 1),
        'memory_limit' => ini_get('memory_limit'),
        'applied' => $apply,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
} catch (Throwable $exception) {
    fwrite(STDERR, 'Large import test failed: ' . $exception->getMessage() . "\n");
    exit(1);
} finally {
    if (is_file($path) && str_contains($path, 'enrolment-sync-large')) {
        @unlink($path);
    }
}

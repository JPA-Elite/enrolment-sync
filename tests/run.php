<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/autoload.php';

use EnrolmentSync\Config;
use EnrolmentSync\Database;
use EnrolmentSync\Import\DateParser;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\RowValidator;
use EnrolmentSync\Import\ValueNormalizer;
use EnrolmentSync\Schema;

final class TestFailure extends RuntimeException
{
}

/** @var list<array{0: string, 1: callable(): void}> $tests */
$tests = [];

function test(string $name, callable $callback): void
{
    global $tests;
    $tests[] = [$name, $callback];
}

function fail(string $message): never
{
    throw new TestFailure($message);
}

function assertTrue(bool $condition, string $message = 'Expected condition to be true.'): void
{
    if (!$condition) {
        fail($message);
    }
}

function assertSame(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        fail(($message === '' ? 'Values differ.' : $message)
            . ' Expected ' . var_export($expected, true)
            . ', got ' . var_export($actual, true) . '.');
    }
}

function assertContains(string $needle, string $haystack, string $message = ''): void
{
    if (!str_contains($haystack, $needle)) {
        fail(($message === '' ? 'String not found.' : $message)
            . ' Needle: ' . var_export($needle, true)
            . ' Haystack: ' . var_export($haystack, true));
    }
}

function assertNull(mixed $value, string $message = ''): void
{
    if ($value !== null) {
        fail(($message === '' ? 'Expected null.' : $message) . ' Got ' . var_export($value, true) . '.');
    }
}

function utc(?string $value): ?string
{
    if ($value === null) {
        return null;
    }

    return (new DateTimeImmutable($value))
        ->setTimezone(new DateTimeZone('UTC'))
        ->format('Y-m-d\TH:i:s\Z');
}

/**
 * @param list<list<string>> $rows
 * @param list<string>|null $header
 */
function makeCsv(array $rows, ?array $header = null, string $delimiter = ','): string
{
    $header ??= [
        'email', 'first_name', 'last_name', 'course_code', 'role',
        'starts_at', 'ends_at', 'status', 'source_updated_at',
    ];

    $handle = fopen('php://temp', 'r+');

    if ($handle === false) {
        fail('Unable to create an in-memory CSV.');
    }

    fputcsv($handle, $header, $delimiter, '"', '');

    foreach ($rows as $row) {
        fputcsv($handle, $row, $delimiter, '"', '');
    }

    rewind($handle);
    $csv = stream_get_contents($handle);
    fclose($handle);

    if ($csv === false) {
        fail('Unable to read the in-memory CSV.');
    }

    return $csv;
}

/** @var list<string> $fixtures */
$fixtures = [];

function fixture(string $contents): string
{
    global $fixtures;

    $path = tempnam(sys_get_temp_dir(), 'enrolment-sync-');

    if ($path === false || file_put_contents($path, $contents) === false) {
        fail('Unable to write a CSV fixture.');
    }

    $fixtures[] = $path;

    return $path;
}

register_shutdown_function(static function () use (&$fixtures): void {
    foreach ($fixtures as $fixture) {
        @unlink($fixture);
    }
});

/**
 * @return array{summary: array<string, mixed>, rows: array<int, array<string, mixed>>, service: ImportService}
 */
function previewFile(PDO $pdo, Config $config, string $path): array
{
    $rows = [];
    $service = new ImportService($pdo, $config);
    $summary = $service->preview($path, static function (array $row) use (&$rows): void {
        $rows[(int) $row['line']] = $row;
    });

    return ['summary' => $summary, 'rows' => $rows, 'service' => $service];
}

/**
 * @param array<int, array<string, mixed>> $rows
 */
function assertPreviewRow(array $rows, int $line, string $action, string $reason): void
{
    assertTrue(isset($rows[$line]), sprintf('Missing preview row %d.', $line));
    assertSame($action, $rows[$line]['action'], sprintf('Wrong action on line %d.', $line));
    assertSame($reason, $rows[$line]['reason'], sprintf('Wrong reason on line %d.', $line));
}

function resetDatabase(PDO $pdo): void
{
    $pdo->exec('TRUNCATE TABLE import_batches, enrolments, people, courses RESTART IDENTITY CASCADE');
}

/**
 * @return array<string, mixed>|null
 */
function storedEnrolment(PDO $pdo, string $email, string $course): ?array
{
    $statement = $pdo->prepare(<<<'SQL'
        SELECT
            p.email,
            p.first_name,
            p.last_name,
            e.role,
            e.status,
            e.sync_rev,
            e.source_updated_at,
            e.starts_at,
            e.updated_at
        FROM enrolments AS e
        INNER JOIN people AS p ON p.id = e.person_id
        WHERE p.email = ? AND e.course_code = ?
        SQL);
    $statement->execute([$email, $course]);
    $row = $statement->fetch();

    return $row === false ? null : $row;
}

/**
 * @return array<string, mixed>
 */
function cliEnvironment(string $testDbName): array
{
    $environment = getenv();

    if (!is_array($environment)) {
        $environment = [];
    }

    $environment['DB_NAME'] = $testDbName;

    return $environment;
}

/**
 * @param list<string> $arguments
 * @param array<string, string> $environment
 * @return array{exit: int, stdout: string, stderr: string}
 */
function runCli(array $arguments, array $environment): array
{
    [$process, $pipes] = startCli($arguments, $environment);

    return finishCli([$process, $pipes]);
}

/**
 * @param list<string> $arguments
 * @param array<string, string> $environment
 * @return array{0: resource, 1: array<int, resource>}
 */
function startCli(array $arguments, array $environment): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $process = proc_open(
        array_merge([PHP_BINARY], $arguments),
        $descriptors,
        $pipes,
        dirname(__DIR__),
        $environment,
    );

    if (!is_resource($process)) {
        fail('Unable to start the CLI process.');
    }

    fclose($pipes[0]);

    return [$process, $pipes];
}

/**
 * @param array{0: resource, 1: array<int, resource>} $started
 * @return array{exit: int, stdout: string, stderr: string}
 */
function finishCli(array $started): array
{
    [$process, $pipes] = $started;
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);

    return [
        'exit' => $exit,
        'stdout' => $stdout === false ? '' : $stdout,
        'stderr' => $stderr === false ? '' : $stderr,
    ];
}

// ---------------------------------------------------------------------------
// Bootstrap an isolated test database.
// ---------------------------------------------------------------------------

try {
    $baseConfig = Config::fromEnvironment();
} catch (Throwable $exception) {
    fwrite(STDERR, 'Cannot start tests: ' . $exception->getMessage() . "\n");
    exit(1);
}

$testDbName = getenv('TEST_DB_NAME');

if (!is_string($testDbName) || trim($testDbName) === '') {
    $testDbName = 'sync_test';
}

if ($testDbName === $baseConfig->dbName) {
    fwrite(STDERR, "Refusing to run tests against the application database. Set TEST_DB_NAME.\n");
    exit(1);
}

$admin = Database::connectToDatabase($baseConfig, 'postgres');
$quotedTestDb = '"' . str_replace('"', '""', $testDbName) . '"';
$admin->exec('DROP DATABASE IF EXISTS ' . $quotedTestDb . ' WITH (FORCE)');
$admin->exec('CREATE DATABASE ' . $quotedTestDb);

$testConfig = new Config(
    dbHost: $baseConfig->dbHost,
    dbPort: $baseConfig->dbPort,
    dbName: $testDbName,
    dbUser: $baseConfig->dbUser,
    dbPassword: $baseConfig->dbPassword,
    storageDir: $baseConfig->storageDir,
    appTimezone: $baseConfig->appTimezone,
    uploadMaxBytes: $baseConfig->uploadMaxBytes,
);

$pdo = Database::connect($testConfig);
Schema::create($pdo);

fwrite(STDOUT, sprintf("Using test database %s\n\n", $testDbName));

// ---------------------------------------------------------------------------
// Unit tests
// ---------------------------------------------------------------------------

test('email and display name normalisation', static function (): void {
    assertSame('user@example.com', ValueNormalizer::email('  USER@Example.COM '));
    assertSame("O'Brien", ValueNormalizer::name("  o'BRIEN  "));
    assertSame('Mary Jane', ValueNormalizer::name('  MARY   jane '));
    assertSame('Anne-Marie', ValueNormalizer::name('anne-marie'));
    assertSame('José Álvarez', ValueNormalizer::name('JOSÉ   ÁLVAREZ'));
    assertSame('', ValueNormalizer::name('   '));
});

test('Auckland local timestamps are stored as UTC', static function (): void {
    $parser = new DateParser(new DateTimeZone('Pacific/Auckland'));

    assertSame('2026-02-28T20:00:00Z', utc($parser->parse('2026-03-01T09:00:00')?->format(DATE_ATOM)));
    assertSame('2026-05-31T21:00:00Z', utc($parser->parse('2026-06-01T09:00:00')?->format(DATE_ATOM)));
    assertSame('2026-03-01T09:00:00Z', utc($parser->parse('2026-03-01T09:00:00Z')?->format(DATE_ATOM)), 'Explicit Z must be an absolute instant.');
    assertSame('2026-03-01T09:00:00Z', utc($parser->parse('2026-03-01T09:00:00+00:00')?->format(DATE_ATOM)));
    assertSame('2026-02-28T20:00:00Z', utc($parser->parse('2026-03-01T09:00:00+13:00')?->format(DATE_ATOM)));
    assertNull($parser->parse('2026-02-30T09:00:00'), 'Overflowing dates must be rejected.');
    assertNull($parser->parse('2026-09-27T02:30:00'), 'Non-existent DST times must be rejected.');
    assertNull($parser->parse('not a date'));
});

test('validator reports the documented validation reasons', static function (): void {
    $validator = new RowValidator(new DateTimeZone('Pacific/Auckland'));
    $base = [
        'email' => 'user@example.com',
        'first_name' => 'Test',
        'last_name' => 'Person',
        'course_code' => 'CS101',
        'role' => 'student',
        'starts_at' => '2026-03-01T09:00:00',
        'ends_at' => '2026-06-01T09:00:00',
        'status' => 'active',
        'source_updated_at' => '2026-02-01T09:00:00',
    ];

    $missing = $base;
    $missing['last_name'] = '';
    assertSame('missing_field', $validator->validate($missing, 1)->reason);

    $email = $base;
    $email['email'] = 'not-an-email';
    assertSame('invalid_email', $validator->validate($email, 1)->reason);

    $date = $base;
    $date['starts_at'] = 'yesterday';
    assertSame('bad_date', $validator->validate($date, 1)->reason);

    $range = $base;
    $range['ends_at'] = '2026-02-01T09:00:00';
    assertSame('ends_before_start', $validator->validate($range, 1)->reason);

    $role = $base;
    $role['role'] = 'admin';
    assertSame('missing_field', $validator->validate($role, 1)->reason);

    $status = $base;
    $status['status'] = 'pending';
    assertSame('missing_field', $validator->validate($status, 1)->reason);

    assertSame('ok', $validator->validate($base, 1)->reason);
});

// ---------------------------------------------------------------------------
// Import core integration tests
// ---------------------------------------------------------------------------

test('preview classifies validation, duplicates, stale rows and role conflicts', static function () use ($pdo, $testConfig): void {
    $rows = [
        ['alice@example.com', 'Alice', 'Smith', 'CS101', 'student', '2026-03-01T09:00:00', '2026-06-01T17:00:00', 'active', '2026-02-01T08:00:00'],
        ['not-an-email', 'Bob', 'Jones', 'CS101', 'student', '2026-03-01T09:00:00', '2026-06-01T17:00:00', 'active', '2026-02-01T08:00:00'],
        ['missing@example.com', 'Cara', '', 'CS101', 'student', '2026-03-01T09:00:00', '2026-06-01T17:00:00', 'active', '2026-02-01T08:00:00'],
        ['baddate@example.com', 'Dan', 'Lee', 'CS101', 'student', '2026-02-30T09:00:00', '2026-06-01T17:00:00', 'active', '2026-02-01T08:00:00'],
        ['range@example.com', 'Eve', 'Ng', 'CS101', 'student', '2026-06-01T09:00:00', '2026-03-01T09:00:00', 'active', '2026-02-01T08:00:00'],
        ['dup@example.com', 'Fay', 'Lo', 'CS101', 'student', '2026-03-01T09:00:00', '2026-06-01T17:00:00', 'active', '2026-02-05T08:00:00'],
        ['dup@example.com', 'Fay', 'Lo', 'CS101', 'student', '2026-03-01T09:00:00', '2026-06-01T17:00:00', 'active', '2026-02-05T08:00:00'],
        ['dup@example.com', 'Fay', 'Lo', 'CS101', 'student', '2026-03-01T09:00:00', '2026-06-01T17:00:00', 'active', '2026-02-04T08:00:00'],
        ['conflict@example.com', 'Gus', 'Ma', 'CS101', 'student', '2026-03-01T09:00:00', '2026-06-01T17:00:00', 'active', '2026-02-01T08:00:00'],
        ['conflict@example.com', 'Gus', 'Ma', 'CS101', 'teacher', '2026-03-01T09:00:00', '2026-06-01T17:00:00', 'active', '2026-02-01T08:00:00'],
    ];

    $path = fixture(makeCsv($rows));
    $preview = previewFile($pdo, $testConfig, $path);

    assertPreviewRow($preview['rows'], 1, 'create', 'ok');
    assertPreviewRow($preview['rows'], 2, 'skip', 'invalid_email');
    assertPreviewRow($preview['rows'], 3, 'skip', 'missing_field');
    assertPreviewRow($preview['rows'], 4, 'skip', 'bad_date');
    assertPreviewRow($preview['rows'], 5, 'skip', 'ends_before_start');
    assertPreviewRow($preview['rows'], 6, 'create', 'ok');
    assertPreviewRow($preview['rows'], 7, 'skip', 'duplicate_in_file');
    assertPreviewRow($preview['rows'], 8, 'skip', 'stale_source');
    assertPreviewRow($preview['rows'], 9, 'conflict', 'role_conflict_in_file');
    assertPreviewRow($preview['rows'], 10, 'conflict', 'role_conflict_in_file');

    assertSame(10, $preview['summary']['total']);
    assertSame(2, $preview['summary']['by_action']['create']);
    assertSame(6, $preview['summary']['by_action']['skip']);
    assertSame(2, $preview['summary']['by_action']['conflict']);

    // A dry run must not modify persistent data.
    assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM people')->fetchColumn());
    assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());
});

test('apply normalises data and the second import changes nothing', static function () use ($pdo, $testConfig): void {
    $csv = makeCsv([[
        '  ALICE@Example.COM  ',
        '  alice ',
        '  SMITH ',
        'CS101',
        ' Student ',
        '2026-03-01T09:00:00',
        '2026-06-01T17:00:00',
        ' active ',
        '2026-02-01T08:00:00',
    ]]);

    $path = fixture($csv);
    $preview = previewFile($pdo, $testConfig, $path);
    assertPreviewRow($preview['rows'], 1, 'create', 'ok');
    $preview['service']->apply($path);

    $stored = storedEnrolment($pdo, 'alice@example.com', 'CS101');
    assertTrue($stored !== null, 'Expected an enrolment after apply.');
    assertSame('Alice', $stored['first_name']);
    assertSame('Smith', $stored['last_name']);
    assertSame('student', $stored['role']);
    assertSame('active', $stored['status']);
    assertSame('80bf0e70', $stored['sync_rev']);
    assertSame('2026-02-28T20:00:00Z', utc($stored['starts_at']));
    assertSame('2026-01-31T19:00:00Z', utc($stored['source_updated_at']));

    $firstUpdatedAt = (string) $stored['updated_at'];
    $firstPeopleUpdatedAt = (string) $pdo
        ->query("SELECT updated_at FROM people WHERE email = 'alice@example.com'")
        ->fetchColumn();

    $second = previewFile($pdo, $testConfig, $path);
    assertPreviewRow($second['rows'], 1, 'unchanged', 'ok');
    $second['service']->apply($path);

    $storedAgain = storedEnrolment($pdo, 'alice@example.com', 'CS101');
    assertTrue($storedAgain !== null);
    assertSame($firstUpdatedAt, (string) $storedAgain['updated_at'], 'Second apply must not touch the row.');
    assertSame(
        $firstPeopleUpdatedAt,
        (string) $pdo->query("SELECT updated_at FROM people WHERE email = 'alice@example.com'")->fetchColumn(),
        'Second apply must not touch the person either.',
    );
    assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM people')->fetchColumn());
    assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());
});

test('stored data is never overwritten by an older source', static function () use ($pdo, $testConfig): void {
    $v1 = makeCsv([[
        'alice@example.com', 'Alice', 'Smith', 'CS101', 'student',
        '2026-03-01T09:00:00', '2026-06-01T17:00:00', 'active', '2026-02-01T08:00:00',
    ]]);
    $path1 = fixture($v1);
    $first = previewFile($pdo, $testConfig, $path1);
    $first['service']->apply($path1);

    $older = makeCsv([[
        'alice@example.com', 'Alice Changed', 'Smith', 'CS101', 'student',
        '2026-03-01T09:00:00', '2026-06-01T17:00:00', 'suspended', '2026-01-15T08:00:00',
    ]]);
    $pathOlder = fixture($older);
    $stale = previewFile($pdo, $testConfig, $pathOlder);
    assertPreviewRow($stale['rows'], 1, 'skip', 'stale_source');
    $stale['service']->apply($pathOlder);

    $afterStale = storedEnrolment($pdo, 'alice@example.com', 'CS101');
    assertTrue($afterStale !== null);
    assertSame('active', $afterStale['status'], 'Older source must not change status.');
    assertSame('Alice', $afterStale['first_name'], 'Older source must not change the name.');
    assertSame('2026-01-31T19:00:00Z', utc($afterStale['source_updated_at']));

    $newer = makeCsv([[
        'alice@example.com', 'Alicia', 'Smith', 'CS101', 'student',
        '2026-03-01T09:00:00', '2026-06-01T17:00:00', 'suspended', '2026-03-01T08:00:00',
    ]]);
    $pathNewer = fixture($newer);
    $update = previewFile($pdo, $testConfig, $pathNewer);
    assertPreviewRow($update['rows'], 1, 'update', 'ok');
    $update['service']->apply($pathNewer);

    $afterNewer = storedEnrolment($pdo, 'alice@example.com', 'CS101');
    assertTrue($afterNewer !== null);
    assertSame('suspended', $afterNewer['status']);
    assertSame('Alicia', $afterNewer['first_name']);
    assertSame('2026-02-28T19:00:00Z', utc($afterNewer['source_updated_at']));
});

test('equal source timestamps update changed data and then become unchanged', static function () use ($pdo, $testConfig): void {
    $v1 = makeCsv([[
        'equal@example.com', 'Equal', 'Person', 'CS101', 'student',
        '2026-03-01T09:00:00', '2026-06-01T17:00:00', 'active', '2026-02-01T08:00:00',
    ]]);
    $path1 = fixture($v1);
    $first = previewFile($pdo, $testConfig, $path1);
    assertPreviewRow($first['rows'], 1, 'create', 'ok');
    $first['service']->apply($path1);

    $v2 = makeCsv([[
        'equal@example.com', 'Equal', 'Person', 'CS101', 'teacher',
        '2026-03-01T09:00:00', '2026-06-01T17:00:00', 'suspended', '2026-02-01T08:00:00',
    ]]);
    $path2 = fixture($v2);
    $second = previewFile($pdo, $testConfig, $path2);
    assertPreviewRow($second['rows'], 1, 'update', 'ok');
    $second['service']->apply($path2);

    $stored = storedEnrolment($pdo, 'equal@example.com', 'CS101');
    assertTrue($stored !== null);
    assertSame('teacher', $stored['role']);
    assertSame('suspended', $stored['status']);

    $third = previewFile($pdo, $testConfig, $path2);
    assertPreviewRow($third['rows'], 1, 'unchanged', 'ok');
});

test('the newest accepted row supplies the display name for all courses', static function () use ($pdo, $testConfig): void {
    $newerPath = fixture(makeCsv([[
        'names@example.com', 'Newer', 'Name', 'CS101', 'student',
        '2026-03-01T09:00:00', '2026-06-01T17:00:00', 'active', '2026-03-01T08:00:00',
    ]]));
    $newer = previewFile($pdo, $testConfig, $newerPath);
    assertPreviewRow($newer['rows'], 1, 'create', 'ok');
    $newer['service']->apply($newerPath);

    // A new course from an older file is still a create, but its name must not
    // overwrite the name that came from the newer row.
    $olderPath = fixture(makeCsv([[
        'names@example.com', 'Older', 'Name', 'MATH200', 'student',
        '2026-03-01T09:00:00', '2026-06-01T17:00:00', 'active', '2026-02-01T08:00:00',
    ]]));
    $older = previewFile($pdo, $testConfig, $olderPath);
    assertPreviewRow($older['rows'], 1, 'create', 'ok');
    $older['service']->apply($olderPath);

    $person = $pdo
        ->query("SELECT first_name, last_name FROM people WHERE email = 'names@example.com'")
        ->fetch();
    assertTrue($person !== false);
    assertSame('Newer', $person['first_name']);
    assertSame('Name', $person['last_name']);
    assertSame('2026-02-28T19:00:00Z', utc((string) $pdo
        ->query("SELECT name_source_updated_at FROM people WHERE email = 'names@example.com'")
        ->fetchColumn()));
    assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());
});

test('the first duplicate wins even when a later duplicate is newer', static function () use ($pdo, $testConfig): void {
    $path = fixture(makeCsv([
        ['dup@example.com', 'First', 'Winner', 'CS101', 'student', '2026-03-01T09:00:00', '2026-06-01T17:00:00', 'active', '2026-01-01T08:00:00'],
        ['dup@example.com', 'Second', 'Loser', 'CS101', 'student', '2026-03-01T09:00:00', '2026-06-01T17:00:00', 'suspended', '2026-02-01T08:00:00'],
        ['dup@example.com', 'Oldest', 'Loser', 'CS101', 'student', '2026-03-01T09:00:00', '2026-06-01T17:00:00', 'active', '2025-12-01T08:00:00'],
    ]));

    $preview = previewFile($pdo, $testConfig, $path);
    assertPreviewRow($preview['rows'], 1, 'create', 'ok');
    assertPreviewRow($preview['rows'], 2, 'skip', 'duplicate_in_file');
    assertPreviewRow($preview['rows'], 3, 'skip', 'stale_source');
    $preview['service']->apply($path);

    $stored = storedEnrolment($pdo, 'dup@example.com', 'CS101');
    assertTrue($stored !== null);
    assertSame('First', $stored['first_name']);
    assertSame('active', $stored['status']);
});

test('BOM, reordered headers, spaced headers and semicolon delimiters work', static function () use ($pdo, $testConfig): void {
    $csv = "\xEF\xBB\xBFFirst Name;Last Name;Email;Course Code;Role;Starts At;Ends At;Status;Source Updated At;Notes\n"
        . "Alice;Smith;ALICE@EXAMPLE.COM;CS101;student;2026-03-01T09:00:00;2026-06-01T17:00:00;active;2026-02-01T08:00:00;ignored\n";
    $path = fixture($csv);

    $preview = previewFile($pdo, $testConfig, $path);
    assertPreviewRow($preview['rows'], 1, 'create', 'ok');
    assertSame('alice@example.com', $preview['rows'][1]['email']);
    assertSame('Alice', $preview['rows'][1]['first_name']);
});

test('blank data lines keep their 1-based line position', static function () use ($pdo, $testConfig): void {
    $csv = makeCsv([], null) . "\n"
        . 'late@example.com,Late,Person,CS101,student,2026-03-01T09:00:00,2026-06-01T17:00:00,active,2026-02-01T08:00:00' . "\n";
    $path = fixture($csv);

    $preview = previewFile($pdo, $testConfig, $path);
    assertPreviewRow($preview['rows'], 1, 'skip', 'missing_field');
    assertPreviewRow($preview['rows'], 2, 'create', 'ok');
});

test('rows with too many fields are rejected rather than guessed', static function () use ($pdo, $testConfig): void {
    $csv = makeCsv([], null)
        . 'a@example.com,Alice,Smith,CS101,student,2026-03-01T09:00:00,2026-06-01T17:00:00,active,2026-02-01T08:00:00,extra,fields,here' . "\n";
    $path = fixture($csv);

    $preview = previewFile($pdo, $testConfig, $path);
    assertPreviewRow($preview['rows'], 1, 'skip', 'missing_field');
    assertContains('too many fields', $preview['rows'][1]['message']);
});

// ---------------------------------------------------------------------------
// CLI contract tests
// ---------------------------------------------------------------------------

test('CLI dry run prints exactly the required JSON shape and does not write', static function () use ($pdo, $testConfig, $testDbName): void {
    $path = fixture(makeCsv([[
        'cli@example.com', 'Cli', 'User', 'CS101', 'student',
        '2026-03-01T09:00:00', '2026-06-01T17:00:00', 'active', '2026-02-01T08:00:00',
    ]]));
    $environment = cliEnvironment($testDbName);

    $result = runCli(['bin/sync', 'import', '--file', $path, '--dry-run', '--format=json'], $environment);
    assertSame(0, $result['exit'], 'CLI failed: ' . $result['stderr']);
    assertSame('', $result['stderr']);

    assertSame(
        '{"rows":[{"line":1,"action":"create","reason":"ok"}]}' . "\n",
        $result['stdout'],
        'The JSON dry run must match the brief byte for byte.',
    );

    $decoded = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);
    assertSame(['rows'], array_keys($decoded));
    assertSame(1, count($decoded['rows']));
    assertSame(['line', 'action', 'reason'], array_keys($decoded['rows'][0]));
    assertSame(1, $decoded['rows'][0]['line']);
    assertSame('create', $decoded['rows'][0]['action']);
    assertSame('ok', $decoded['rows'][0]['reason']);

    assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());
});

test('CLI help and usage errors do not need database configuration', static function (): void {
    $environment = ['PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'];

    $help = runCli(['bin/sync', 'help'], $environment);
    assertSame(0, $help['exit'], 'CLI help failed: ' . $help['stderr']);
    assertContains('Usage:', $help['stdout']);

    $unknown = runCli(['bin/sync', 'not-a-command'], $environment);
    assertSame(2, $unknown['exit']);
    assertContains('Unknown command', $unknown['stderr']);

    $missingArgument = runCli(['bin/sync', 'import'], $environment);
    assertSame(2, $missingArgument['exit']);
    assertContains('requires --file', $missingArgument['stderr']);
});

test('CLI reports missing files and missing headers clearly', static function () use ($testDbName): void {
    $environment = cliEnvironment($testDbName);

    $missingFile = runCli(['bin/sync', 'import', '--file', '/does/not/exist.csv', '--dry-run'], $environment);
    assertSame(2, $missingFile['exit']);
    assertContains('File not found', $missingFile['stderr']);

    $badHeader = fixture("email,first_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
        . "a@example.com,Alice,CS101,student,2026-03-01T09:00:00,2026-06-01T17:00:00,active,2026-02-01T08:00:00\n");
    $headerResult = runCli(['bin/sync', 'import', '--file', $badHeader, '--dry-run'], $environment);
    assertSame(2, $headerResult['exit']);
    assertContains('missing required column', $headerResult['stderr']);
    assertContains('last_name', $headerResult['stderr']);
});

// ---------------------------------------------------------------------------
// Concurrency
// ---------------------------------------------------------------------------

test('two concurrent imports serialise and never let an older file win', static function () use ($pdo, $testDbName): void {
    $older = fixture(makeCsv([[
        'race@example.com', 'Race', 'Older', 'CS101', 'student',
        '2026-03-01T09:00:00', '2026-06-01T17:00:00', 'active', '2026-01-01T08:00:00',
    ]]));
    $newer = fixture(makeCsv([[
        'race@example.com', 'Race', 'Newer', 'CS101', 'student',
        '2026-03-01T09:00:00', '2026-06-01T17:00:00', 'suspended', '2026-02-01T08:00:00',
    ]]));
    $environment = cliEnvironment($testDbName);

    $first = startCli(['bin/sync', 'import', '--file', $older, '--format=json'], $environment);
    $second = startCli(['bin/sync', 'import', '--file', $newer, '--format=json'], $environment);

    $firstResult = finishCli($first);
    $secondResult = finishCli($second);

    assertSame(0, $firstResult['exit'], 'First concurrent import failed: ' . $firstResult['stderr']);
    assertSame(0, $secondResult['exit'], 'Second concurrent import failed: ' . $secondResult['stderr']);

    $stored = storedEnrolment($pdo, 'race@example.com', 'CS101');
    assertTrue($stored !== null);
    assertSame('suspended', $stored['status'], 'The newer file must win regardless of execution order.');
    assertSame('Newer', $stored['last_name']);
    assertSame('2026-01-31T19:00:00Z', utc($stored['source_updated_at']));
});

// ---------------------------------------------------------------------------
// Runner
// ---------------------------------------------------------------------------

$failures = 0;
$startedAt = microtime(true);

foreach ($tests as [$name, $callback]) {
    resetDatabase($pdo);

    try {
        $callback();
        fwrite(STDOUT, "PASS  {$name}\n");
    } catch (Throwable $exception) {
        $failures++;
        fwrite(STDOUT, "FAIL  {$name}\n      " . str_replace("\n", "\n      ", $exception->getMessage()) . "\n");
    }
}

$duration = microtime(true) - $startedAt;
fwrite(STDOUT, sprintf(
    "\n%d test(s), %d failure(s), %.2fs\n",
    count($tests),
    $failures,
    $duration,
));

exit($failures === 0 ? 0 : 1);

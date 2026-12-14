<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use EnrolmentSync\Batch\BatchRepository;
use EnrolmentSync\Config;
use EnrolmentSync\Import\ImportException;
use EnrolmentSync\Import\ImportService;
use RuntimeException;
use Throwable;

/**
 * Minimal MCP server over stdio.
 *
 * preview_import copies the file into application storage, scores it and
 * issues a token. apply_import only accepts a token created by preview_import,
 * verifies that the stored file still matches its preview hash, and then runs
 * the same import core as the CLI and HTTP API.
 */
final class McpServer
{
    private const PROTOCOL_VERSION = '2024-11-05';

    public function __construct(
        private readonly Config $config,
        private readonly ImportService $imports,
        private readonly BatchRepository $batches,
    ) {
    }

    public function run(): void
    {
        while (($line = fgets(STDIN)) !== false) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            $response = $this->handleLine($line);

            if ($response === null) {
                continue;
            }

            fwrite(STDOUT, json_encode(
                $response,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            ) . "\n");
            fflush(STDOUT);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function handleLine(string $line): ?array
    {
        $message = json_decode($line, true);

        if (!is_array($message)) {
            return $this->errorResponse(null, -32700, 'Parse error.');
        }

        if (isset($message[0]) && is_array($message[0])) {
            $responses = [];

            foreach ($message as $item) {
                if (!is_array($item)) {
                    continue;
                }

                $response = $this->handleMessage($item);

                if ($response !== null) {
                    $responses[] = $response;
                }
            }

            return $responses === [] ? null : $responses;
        }

        return $this->handleMessage($message);
    }

    /**
     * @param array<string, mixed> $message
     * @return array<string, mixed>|null
     */
    private function handleMessage(array $message): ?array
    {
        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;
        $isNotification = !array_key_exists('id', $message);

        if (!is_string($method)) {
            return $this->errorResponse($id, -32600, 'Invalid request.');
        }

        if ($method === 'notifications/initialized' || $method === 'notifications/cancelled') {
            return null;
        }

        $result = match ($method) {
            'initialize' => [
                'protocolVersion' => self::PROTOCOL_VERSION,
                'capabilities' => ['tools' => new \stdClass()],
                'serverInfo' => [
                    'name' => 'enrolment-sync-mcp',
                    'version' => '1.0.0',
                ],
            ],
            'ping' => new \stdClass(),
            'tools/list' => ['tools' => $this->toolDefinitions()],
            'tools/call' => $this->callTool($message['params'] ?? null),
            default => null,
        };

        if ($method === 'tools/call') {
            /** @var array<string, mixed>|null $result */
            return $isNotification ? null : $this->successResponse($id, $result);
        }

        if ($result === null) {
            return $isNotification ? null : $this->errorResponse($id, -32601, 'Method not found.');
        }

        return $isNotification ? null : $this->successResponse($id, $result);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function toolDefinitions(): array
    {
        return [
            [
                'name' => 'preview_import',
                'description' => 'Validate and classify a CSV import, returning a token and a diff summary. '
                    . 'Nothing is written to the enrolment database.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'file' => [
                            'type' => 'string',
                            'description' => 'Path to the CSV file. Relative paths are resolved from the server working directory.',
                        ],
                    ],
                    'required' => ['file'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'apply_import',
                'description' => 'Apply an import that was previously previewed. Requires the token issued by preview_import.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'token' => [
                            'type' => 'string',
                            'description' => 'Token returned by preview_import.',
                        ],
                    ],
                    'required' => ['token'],
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    /**
     * @param mixed $params
     * @return array<string, mixed>
     */
    private function callTool(mixed $params): array
    {
        try {
            if (!is_array($params) || !isset($params['name']) || !is_string($params['name'])) {
                throw new RuntimeException('Invalid tool call.');
            }

            $arguments = $params['arguments'] ?? [];

            if (!is_array($arguments)) {
                throw new RuntimeException('Tool arguments must be an object.');
            }

            $result = match ($params['name']) {
                'preview_import' => $this->previewTool($arguments),
                'apply_import' => $this->applyTool($arguments),
                default => throw new RuntimeException(sprintf('Unknown tool: %s', $params['name'])),
            };

            return [
                'content' => [[
                    'type' => 'text',
                    'text' => json_encode(
                        $result,
                        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
                    ),
                ]],
                'isError' => false,
            ];
        } catch (Throwable $exception) {
            return [
                'content' => [[
                    'type' => 'text',
                    'text' => $exception->getMessage(),
                ]],
                'isError' => true,
            ];
        }
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function previewTool(array $arguments): array
    {
        $file = $arguments['file'] ?? null;

        if (!is_string($file) || trim($file) === '') {
            throw new RuntimeException('The file argument is required.');
        }

        $path = $this->resolvePath($file);

        if (!is_file($path) || !is_readable($path)) {
            throw new ImportException(sprintf('File not found or not readable: %s', $path));
        }

        $this->config->ensureStorageDirectories();
        $token = bin2hex(random_bytes(16));
        $copyPath = $this->config->mcpDir() . DIRECTORY_SEPARATOR . $token . '.csv';
        $previewPath = $this->config->mcpDir() . DIRECTORY_SEPARATOR . $token . '.preview.jsonl';

        if (!copy($path, $copyPath)) {
            throw new RuntimeException('Unable to copy the file into application storage.');
        }

        $sha256 = hash_file('sha256', $copyPath);

        if ($sha256 === false) {
            @unlink($copyPath);
            throw new RuntimeException('Unable to checksum the file.');
        }

        $previewHandle = @fopen($previewPath, 'wb');

        if ($previewHandle === false) {
            @unlink($copyPath);
            throw new RuntimeException('Unable to create the preview file.');
        }

        try {
            $summary = $this->imports->preview($copyPath, static function (array $row) use ($previewHandle): void {
                $line = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

                if (fwrite($previewHandle, $line . "\n") === false) {
                    throw new RuntimeException('Unable to write the preview file.');
                }
            });
        } catch (Throwable $exception) {
            fclose($previewHandle);
            @unlink($copyPath);
            @unlink($previewPath);

            throw $exception;
        }

        fclose($previewHandle);

        $this->batches->create(
            $token,
            basename($path),
            $copyPath,
            $previewPath,
            $sha256,
            $summary,
        );

        return [
            'token' => $token,
            'status' => 'previewed',
            'summary' => $summary,
            'sample_rows' => $this->sampleRows($previewPath, 20),
            'next_step' => 'Call apply_import with this token only after reviewing the preview.',
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function applyTool(array $arguments): array
    {
        $token = $arguments['token'] ?? null;

        if (!is_string($token) || preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            throw new RuntimeException('A token issued by preview_import is required.');
        }

        $batch = $this->batches->find($token);

        if ($batch === null) {
            throw new RuntimeException('Unknown token. Run preview_import first.');
        }

        if ($batch['status'] !== 'previewed') {
            throw new RuntimeException(sprintf('This import is already %s.', (string) $batch['status']));
        }

        $sourcePath = (string) $batch['source_path'];

        if (!is_file($sourcePath) || !is_readable($sourcePath)) {
            throw new RuntimeException('The previewed file is no longer available. Preview it again.');
        }

        $sha256 = hash_file('sha256', $sourcePath);

        if ($sha256 === false || !hash_equals((string) $batch['file_sha256'], $sha256)) {
            throw new RuntimeException('The previewed file changed. Preview it again.');
        }

        $summary = $this->imports->apply($sourcePath);
        $this->batches->markApplied($token, $summary);

        return [
            'token' => $token,
            'status' => 'applied',
            'summary' => $summary,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sampleRows(string $path, int $limit): array
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return [];
        }

        $rows = [];

        while (count($rows) < $limit && ($line = fgets($handle)) !== false) {
            $row = json_decode($line, true);

            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        fclose($handle);

        return $rows;
    }

    private function resolvePath(string $path): string
    {
        if (preg_match('/^(?:[A-Za-z]:[\\\\\/]|[\\\\\/]{2}|[\\\\\/])/', $path) === 1) {
            return $path;
        }

        return getcwd() . DIRECTORY_SEPARATOR . $path;
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function successResponse(mixed $id, array $result): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function errorResponse(mixed $id, int $code, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ];
    }
}

<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/autoload.php';

use EnrolmentSync\Config;
use EnrolmentSync\Http\Api;

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

try {
    $api = new Api(Config::fromEnvironment());
    $api->run();
} catch (Throwable $exception) {
    error_log('Bootstrap error: ' . $exception->getMessage());

    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'The application could not start.']);
    }
}

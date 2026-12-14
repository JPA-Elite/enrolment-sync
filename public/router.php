<?php

declare(strict_types=1);

// Router for PHP's built-in development server. Existing files are served
// directly; everything else goes through the API front controller.
if (PHP_SAPI === 'cli-server') {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

    if (is_string($path) && $path !== '/' && is_file(__DIR__ . $path)) {
        return false;
    }
}

require __DIR__ . '/index.php';

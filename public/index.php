<?php
declare(strict_types=1);

// Bootstrap/configuration errors must never become PHP diagnostics in the response.
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
header_remove('X-Powered-By');

try {
    /** @var RouteJet\Application $app */
    $app = require dirname(__DIR__) . '/bootstrap/app.php';
    $app->run();
} catch (Throwable $exception) {
    error_log((string) $exception);
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8', true);
    header('Cache-Control: no-store', true);
    header('X-Content-Type-Options: nosniff', true);
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') {
        echo '{"error":"Internal Server Error"}';
    }
}

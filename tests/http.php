<?php
declare(strict_types=1);

// Exercise the actual front controller and HTTP headers, using only PHP tooling.
// This is an integration test, not an FPM benchmark.
$base = dirname(__DIR__);
$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($socket === false) {
    throw new RuntimeException($error, $errno);
}
$address = stream_socket_get_name($socket, false);
fclose($socket);
$log = tempnam(sys_get_temp_dir(), 'routejet-http-');
if ($log === false) {
    throw new RuntimeException('Cannot create server log.');
}
$process = proc_open(
    [PHP_BINARY, '-S', $address, '-t', $base . '/public', $base . '/public/index.php'],
    [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
    $pipes,
    $base,
    null,
    ['bypass_shell' => true],
);
if (!is_resource($process)) {
    unlink($log);
    throw new RuntimeException('Cannot start test server.');
}
fclose($pipes[0]);
$checks = 0;
function checkHttp(bool $condition, string $message): void
{
    global $checks;
    ++$checks;
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
function sendHttp(string $method, string $path, string $body = ''): array
{
    global $address;
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => "Content-Type: application/json\r\nConnection: close\r\n",
        'content' => $body,
        'ignore_errors' => true,
        'timeout' => 5,
    ]]);
    $result = file_get_contents('http://' . $address . $path, false, $context);
    if ($result === false) {
        throw new RuntimeException('HTTP request failed.');
    }
    $headers = $http_response_header ?? [];
    preg_match('/^HTTP\/\S+ (\d+)/', $headers[0] ?? '', $match);
    $map = [];
    foreach (array_slice($headers, 1) as $line) {
        if (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $map[strtolower($name)] = trim($value);
        }
    }
    return [(int) ($match[1] ?? 0), $result, $map];
}
try {
    $ready = false;
    for ($attempt = 0; $attempt < 60; ++$attempt) {
        $probe = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
        if ($probe !== false) {
            fclose($probe);
            $ready = true;
            break;
        }
        usleep(50000);
    }
    checkHttp($ready, 'Test server did not start: ' . file_get_contents($log));
    [$status, $body, $headers] = sendHttp('GET', '/health?probe=1');
    checkHttp($status === 200 && $body === '{"status":"ok"}', 'Health response failed.');
    checkHttp(($headers['content-type'] ?? '') === 'application/json; charset=utf-8', 'JSON content type missing.');
    checkHttp(($headers['x-content-type-options'] ?? '') === 'nosniff', 'nosniff header missing.');
    checkHttp(!isset($headers['x-powered-by']), 'PHP version must not be exposed.');
    [$status, $body] = sendHttp('GET', '/%68ealth');
    checkHttp($status === 200 && $body === '{"status":"ok"}', 'Encoded route alias must normalize before matching.');
    [$status] = sendHttp('GET', '/users/bad%2fpath');
    checkHttp($status === 400, 'Encoded separator must be rejected.');
    [$status] = sendHttp('GET', '/users/bad%00path');
    checkHttp($status === 400, 'Encoded NUL must be rejected.');
    [$status, $body] = sendHttp('GET', '/users/a%20b');
    checkHttp($status === 200 && $body === '{"id":"a b"}', 'Parameter decoding failed.');
    [$status, $body] = sendHttp('HEAD', '/health');
    checkHttp($status === 200 && $body === '', 'HEAD must emit no body.');
    [$status, $body] = sendHttp('HEAD', '/missing');
    checkHttp($status === 404 && $body === '', 'HEAD error must emit no body.');
    [$status, $body, $headers] = sendHttp('OPTIONS', '/health');
    checkHttp($status === 204 && $body === '', 'Automatic OPTIONS failed.');
    checkHttp(($headers['allow'] ?? '') === 'GET, HEAD, OPTIONS', 'OPTIONS Allow header failed.');
    [$status, $body, $headers] = sendHttp('POST', '/health');
    checkHttp($status === 405 && isset($headers['allow']), '405 response failed.');
    [$status, $body] = sendHttp('POST', '/echo', '{"value":42}');
    checkHttp($status === 200 && $body === '{"value":42}', 'JSON request failed.');
    [$status, $body] = sendHttp('POST', '/echo', '{broken');
    checkHttp($status === 400 && $body === '{"error":"Invalid JSON body."}', 'Invalid JSON response failed.');
    [$status, $body, $headers] = sendHttp('POST', '/echo', str_repeat('x', 1048577));
    checkHttp($status === 413 && $body === '{"error":"Content Too Large"}', 'Oversized body must be rejected.');
    checkHttp(($headers['cache-control'] ?? '') === 'no-store', 'Error responses must not be cached.');
    // No Content-Length: exercise the bounded php://input read, not header checks.
    $connection = stream_socket_client('tcp://' . $address, $errno, $error, 5);
    if ($connection === false) {
        throw new RuntimeException($error, $errno);
    }
    stream_set_timeout($connection, 5);
    try {
        $chunk = str_repeat('x', 1048577);
        $wire = "POST /echo HTTP/1.1\r\nHost: " . $address . "\r\nContent-Type: application/json\r\n"
            . "Transfer-Encoding: chunked\r\nConnection: close\r\n\r\n"
            . dechex(strlen($chunk)) . "\r\n" . $chunk . "\r\n0\r\n\r\n";
        $offset = 0;
        while ($offset < strlen($wire)) {
            $written = fwrite($connection, substr($wire, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Unable to write chunked test request.');
            }
            $offset += $written;
        }
        $raw = stream_get_contents($connection);
        checkHttp(is_string($raw) && preg_match('/^HTTP\/\S+ 413\b/', $raw) === 1
            && str_contains($raw, '{"error":"Content Too Large"}'), 'Chunked bodies must obey the body limit.');
    } finally {
        fclose($connection);
    }
    [$status] = sendHttp('GET', '/health/');
    checkHttp($status === 404, 'Trailing-slash policy failed.');
    [$status] = sendHttp('GET', '/autoload.php');
    checkHttp($status === 404, 'Internal files must not be served.');
    [$status, $body] = sendHttp('GET', '/config.php');
    checkHttp($status === 404 && $body === '{"error":"Not Found"}', 'Root configuration must not be served.');
    // The shipped config.php has auth disabled: the auth routes answer 404.
    [$status, $body, $headers] = sendHttp('POST', '/auth/login', '{"email":"a@example.com","password":"password1"}');
    checkHttp($status === 404 && $body === '{"error":"Not Found"}' && ($headers['cache-control'] ?? '') === 'no-store',
        'Disabled auth login must be 404.');
    [$status, $body] = sendHttp('GET', '/auth/me');
    checkHttp($status === 404 && $body === '{"error":"Not Found"}', 'Disabled auth me must be 404.');
    [$status, , $headers] = sendHttp('GET', '/auth/login');
    checkHttp($status === 405 && ($headers['allow'] ?? '') === 'POST, OPTIONS', 'Auth routes must be registered (and cached).');
    echo "Passed {$checks} HTTP checks (" . (is_file($base . '/var/cache/routes.php') ? 'cached' : 'uncached') . ").\n";
} finally {
    proc_terminate($process);
    proc_close($process);
    unlink($log);
}

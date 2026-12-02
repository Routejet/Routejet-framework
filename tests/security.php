<?php
declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';

use RouteJet\Http\HttpException;
use RouteJet\Http\Kernel;
use RouteJet\Http\Middleware;
use RouteJet\Http\Request;
use RouteJet\Http\Response;
use RouteJet\Routing\Router;

final class DenyProtectedRoute implements Middleware
{
    public function handle(Request $request, Closure $next): Response
    {
        return Response::json(['error' => 'Denied'], 403);
    }
}

$checks = 0;
function verify(mixed $expected, mixed $actual): void
{
    global $checks;
    ++$checks;
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}
function rejectRequest(int $status, Closure $callback): void
{
    try {
        $callback();
    } catch (HttpException $e) {
        verify($status, $e->status);
        return;
    }
    throw new RuntimeException('Expected HTTP rejection.');
}
function rejectHeader(array $headers, bool $json = false): void
{
    try {
        $json ? Response::json([], headers: $headers) : new Response('', headers: $headers);
    } catch (InvalidArgumentException) {
        verify(true, true);
        return;
    }
    throw new RuntimeException('Expected unsafe header rejection.');
}

// An encoded alias must reach the protected static route, not the open wildcard.
$router = new Router();
$router->get('/users/admin', [App\Http\HealthController::class, 'show'], [DenyProtectedRoute::class]);
$router->get('/users/{id}', [App\Http\HealthController::class, 'user']);
foreach ([$router, Router::fromCompiled($router->export())] as $routes) {
    $kernel = new Kernel($routes);
    foreach (['/users/admin', '/users/%61dmin', '/%75sers/admin', '/users/a%64min'] as $path) {
        verify(403, $kernel->handle(new Request('GET', $path))->status);
    }
    verify('{"id":"a b"}', $kernel->handle(new Request('GET', '/users/a%20b'))->body);
    verify('{"id":"%2f"}', $kernel->handle(new Request('GET', '/users/%252f'))->body);
}

foreach (['/bad%', '/bad%xx', '/bad%00', '/bad%0d%0a', '/bad%7f', '/bad%2fpath', '/bad%5Cpath',
    '/bad\\path', '/a/../b', '/a/%2e%2e/b', '/a/./b', '//host/path', '/a//b', '/bad?query', '/bad%3fquery', '/bad%23fragment', '/bad%ff'] as $path) {
    rejectRequest(400, fn () => new Request('GET', $path));
}
rejectRequest(414, fn () => new Request('GET', '/' . str_repeat('a', 8192)));
rejectRequest(400, fn () => new Request("GET\r\nInjected", '/'));

verify('1234', (new Request('POST', '/', body: '1234', maxBodyBytes: 4))->body());
rejectRequest(413, fn () => new Request('POST', '/', body: '12345', maxBodyBytes: 4));
rejectRequest(413, fn () => new Request('POST', '/', server: ['CONTENT_LENGTH' => '5'], maxBodyBytes: 4));
rejectRequest(413, fn () => new Request('POST', '/', server: ['CONTENT_LENGTH' => str_repeat('9', 100)], maxBodyBytes: 4));
rejectRequest(400, fn () => new Request('POST', '/', server: ['CONTENT_LENGTH' => '-1']));
rejectRequest(400, fn () => new Request('POST', '/', server: ['CONTENT_LENGTH' => '1, 2']));

foreach (['/a/../b', '/a/./b', '/a//b', '/a\\b'] as $path) {
    try {
        (new Router())->get($path, fn () => []);
        throw new LogicException('Unsafe route declaration should fail.');
    } catch (InvalidArgumentException) {
        verify(true, true);
    }
}

foreach (["\x00", "\x01", "\x08", "\x0a", "\x0b", "\x0c", "\x0d", "\x1f", "\x7f"] as $control) {
    rejectHeader(['X-Test' => 'value' . $control . 'bad']);
}
rejectHeader(['X-Test' => 'a', 'x-test' => 'b']);
rejectHeader(['Content-Length' => '1']);
rejectHeader(['TRANSFER-ENCODING' => 'chunked']);
rejectHeader(['content-type' => 'text/html'], true);
verify("a\tb", (new Response('', headers: ['X-Test' => "a\tb"]))->headers['X-Test']);

$kernel = new Kernel(new Router());
verify('{"error":"Internal Server Error"}', $kernel->error(new HttpException(503, 'database-password'))->body);
verify('no-store', $kernel->error(new HttpException(400, 'Bad Request', ['cache-control' => 'public']))->headers['Cache-Control']);
verify('{"error":"bad-\ufffd"}', $kernel->error(new HttpException(400, "bad-\xff"))->body);
verify('{"error":"development-only"}', (new Kernel(new Router(), debug: true))->error(new HttpException(500, 'development-only'))->body);

// Test bootstrap faults in an isolated project, without modifying real config/code.
$root = sys_get_temp_dir() . '/routejet-security-' . bin2hex(random_bytes(8));
mkdir($root . '/public', 0700, true);
mkdir($root . '/bootstrap', 0700);
copy(dirname(__DIR__) . '/public/index.php', $root . '/public/index.php');
try {
    foreach (["<?php throw new RuntimeException('secret-bootstrap-value');", "<?php this is invalid PHP secret-bootstrap-value"] as $source) {
        file_put_contents($root . '/bootstrap/app.php', $source);
        foreach (['GET', 'HEAD'] as $method) {
            $script = '$_SERVER["REQUEST_METHOD"] = $argv[2]; require $argv[1]; echo "|" . http_response_code();';
            $process = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-r', $script, $root . '/public/index.php', $method],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
            if (!is_resource($process)) {
                throw new RuntimeException('Cannot start bootstrap test.');
            }
            fclose($pipes[0]);
            $output = stream_get_contents($pipes[1]);
            $log = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            verify(0, proc_close($process));
            verify(($method === 'HEAD' ? '' : '{"error":"Internal Server Error"}') . '|500', $output);
            verify(true, $log !== '');
        }
    }
} finally {
    unlink($root . '/public/index.php');
    unlink($root . '/bootstrap/app.php');
    rmdir($root . '/public');
    rmdir($root . '/bootstrap');
    rmdir($root);
}

echo "Passed {$checks} security checks.\n";

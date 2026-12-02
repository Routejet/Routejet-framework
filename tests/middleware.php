<?php
declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';

use RouteJet\Application;
use RouteJet\Http\HttpException;
use RouteJet\Http\Kernel;
use RouteJet\Http\Middleware;
use RouteJet\Http\Request;
use RouteJet\Http\Response;
use RouteJet\Routing\Router;

final class MiddlewareTrace
{
    public static array $events = [];
    public static int $constructed = 0;
}
final class OuterMiddleware implements Middleware
{
    public function handle(Request $request, Closure $next): Response
    {
        MiddlewareTrace::$events[] = 'outer before';
        $response = $next($request);
        MiddlewareTrace::$events[] = 'outer after';
        return new Response($response->body, $response->status, ['X-Outer' => 'yes'] + $response->headers);
    }
}
final class InnerMiddleware implements Middleware
{
    public function __construct() { ++MiddlewareTrace::$constructed; }
    public function handle(Request $request, Closure $next): Response
    {
        MiddlewareTrace::$events[] = 'inner before';
        $response = $next($request);
        MiddlewareTrace::$events[] = 'inner after';
        return $response;
    }
}
final class StopMiddleware implements Middleware
{
    public function handle(Request $request, Closure $next): Response
    {
        return Response::json(['error' => 'Stopped'], 403);
    }
}
final class ThrowMiddleware implements Middleware
{
    public function handle(Request $request, Closure $next): Response
    {
        throw new HttpException(429, 'Too Many Requests', ['Retry-After' => '10']);
    }
}
final class RewriteMiddleware implements Middleware
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next(new Request('GET', '/run'));
    }
}

$checks = 0;
function expect(mixed $expected, mixed $actual): void
{
    global $checks;
    ++$checks;
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}
function rejects(Closure $callback): void
{
    try {
        $callback();
    } catch (InvalidArgumentException) {
        expect(true, true);
        return;
    }
    throw new RuntimeException('Expected invalid middleware registration to fail.');
}

$router = new Router();
$router->get('/run', function () {
    MiddlewareTrace::$events[] = 'handler';
    return ['ok' => true];
}, [InnerMiddleware::class]);
$kernel = new Kernel($router, middleware: [OuterMiddleware::class]);
$result = $kernel->handle(new Request('GET', '/run'));
expect(['outer before', 'inner before', 'handler', 'inner after', 'outer after'], MiddlewareTrace::$events);
expect('{"ok":true}', $result->body);
expect('yes', $result->headers['X-Outer']);
expect('application/json; charset=utf-8', $result->headers['Content-Type']);
$kernel->handle(new Request('GET', '/run'));
expect(2, MiddlewareTrace::$constructed); // Fresh middleware for each request.

MiddlewareTrace::$events = [];
$ordered = new Kernel($router, middleware: [OuterMiddleware::class, InnerMiddleware::class]);
$ordered->handle(new Request('GET', '/run'));
expect(['outer before', 'inner before', 'inner before', 'handler', 'inner after', 'inner after', 'outer after'], MiddlewareTrace::$events);
$rewritten = (new Kernel($router, middleware: [RewriteMiddleware::class]))->handle(new Request('GET', '/elsewhere'));
expect('{"ok":true}', $rewritten->body);

$before = MiddlewareTrace::$constructed;
$stop = new Kernel($router, middleware: [StopMiddleware::class, InnerMiddleware::class]);
expect(403, $stop->handle(new Request('GET', '/run'))->status);
expect($before, MiddlewareTrace::$constructed);
$router->get('/stop', fn () => throw new RuntimeException('Handler must not run'), [StopMiddleware::class, InnerMiddleware::class]);
expect(403, $kernel->handle(new Request('GET', '/stop'))->status);
expect($before, MiddlewareTrace::$constructed);

$router->get('/throw', fn () => [], [ThrowMiddleware::class]);
$result = $kernel->handle(new Request('GET', '/throw'));
expect(429, $result->status);
expect('10', $result->headers['Retry-After']);
expect('yes', $result->headers['X-Outer']);
$result = (new Kernel($router, middleware: [ThrowMiddleware::class]))->handle(new Request('GET', '/run'));
expect(429, $result->status);

// Global middleware wraps rendered route errors and automatic OPTIONS responses.
foreach ([['GET', '/missing', 404], ['POST', '/run', 405], ['OPTIONS', '/run', 204]] as [$method, $path, $status]) {
    MiddlewareTrace::$events = [];
    $result = $kernel->handle(new Request($method, $path));
    expect($status, $result->status);
    expect('yes', $result->headers['X-Outer']);
    expect(['outer before', 'outer after'], MiddlewareTrace::$events);
}
MiddlewareTrace::$events = [];
$kernel->handle(new Request('HEAD', '/run'));
expect(['outer before', 'inner before', 'handler', 'inner after', 'outer after'], MiddlewareTrace::$events);

foreach (['get', 'head', 'post', 'put', 'patch', 'delete', 'options'] as $method) {
    $r = new Router();
    $r->$method('/endpoint', [App\Http\HealthController::class, 'show'], [App\Http\Middleware\AddPoweredBy::class]);
    // Write and read actual PHP to verify controller and middleware cache export.
    $file = tempnam(sys_get_temp_dir(), 'routejet-middleware-');
    if ($file === false) {
        throw new RuntimeException('Cannot create test cache.');
    }
    try {
        file_put_contents($file, '<?php return ' . var_export($r->export(), true) . ';');
        $cached = Router::fromCompiled(require $file);
        foreach ([$r, $cached] as $routes) {
            $result = (new Kernel($routes))->handle(new Request(strtoupper($method), '/endpoint'));
            expect(200, $result->status);
            expect('RouteJet', $result->headers['X-Powered-By']);
        }
    } finally {
        unlink($file);
    }
}

// Dynamic routes retain middleware in both source and compiled tables.
$r = new Router();
$r->get('/users/{id}', [App\Http\HealthController::class, 'user'], [StopMiddleware::class]);
foreach ([$r, Router::fromCompiled($r->export())] as $routes) {
    expect(403, (new Kernel($routes))->handle(new Request('GET', '/users/42'))->status);
}
$app = new Application(dirname(__DIR__), middleware: [App\Http\Middleware\AddPoweredBy::class]);
expect('RouteJet', $app->kernel()->handle(new Request('GET', '/health'))->headers['X-Powered-By']);

// An older on-disk table must fail clearly rather than silently lose middleware.
try {
    Router::fromCompiled(['version' => 1, 'static' => [], 'dynamic' => []]);
    throw new LogicException('Old cache should have been rejected.');
} catch (RuntimeException $exception) {
    expect(true, str_contains($exception->getMessage(), 'routes:cache'));
}

foreach ([[stdClass::class], ['MissingMiddleware'], [fn () => null], ['named' => OuterMiddleware::class]] as $invalid) {
    rejects(fn () => new Kernel($router, middleware: $invalid));
    rejects(fn () => (new Router())->get('/invalid', fn () => [], $invalid));
}

echo "Passed {$checks} middleware checks.\n";

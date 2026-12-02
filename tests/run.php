<?php
declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';

use RouteJet\Http\HttpException;
use RouteJet\Http\Kernel;
use RouteJet\Http\Request;
use RouteJet\Http\Response;
use RouteJet\Routing\Router;

$checks = 0;
function same(mixed $expected, mixed $actual): void
{
    global $checks;
    ++$checks;
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}
function raises(string $class, Closure $callback): void
{
    try {
        $callback();
    } catch (Throwable $e) {
        same(true, $e instanceof $class);
        return;
    }
    throw new RuntimeException('Expected exception: ' . $class);
}
function response(Kernel $kernel, string $method, string $path, string $body = ''): Response
{
    return $kernel->handle(new Request($method, $path, body: $body));
}

$router = new Router();
$router->get('/users/{id}', fn (Request $r, string $id) => ['id' => $id]);
$router->get('/users/me', fn () => ['self' => true]);
$router->get('/teams/{team}/users/{id}', fn (Request $r, string $team, string $id) => [$team, $id]);
$router->get('/{scope}/settings', fn (Request $r, string $scope) => [$scope]);
$router->get('/health', [App\Http\HealthController::class, 'show']);
$router->post('/echo', fn (Request $r) => $r->json());
$router->get('/empty', fn () => new Response('ignored', 204));
$router->get('/broken', fn () => throw new RuntimeException('private-secret'));
$router->get('/encoding', fn () => ['bad' => "\xff"]);
$router->head('/health', fn () => new Response('', 202));
$router->options('/explicit', fn () => new Response('', 204, ['X-Explicit' => 'yes']));
$router->get('/api/{resource}/{id}', fn () => ['generic' => true]);
$router->get('/api/users/{id}', fn (Request $r, string $id) => ['specific' => $id]);
$router->get('/trailing/{id}/', fn (Request $r, string $id) => [$id]);
$router->get('/{first}/{second}/{third}', fn () => ['fallback' => true]);
$kernel = new Kernel($router);
same('{"specific":"42"}', response($kernel, 'GET', '/api/users/42')->body);
same('{"generic":true}', response($kernel, 'GET', '/api/posts/42')->body);
same('{"fallback":true}', response($kernel, 'GET', '/other/posts/42')->body);
same('["42"]', response($kernel, 'GET', '/trailing/42/')->body);
same('{"self":true}', response($kernel, 'GET', '/users/me')->body);
same('{"id":"a b"}', response($kernel, 'GET', '/users/a%20b')->body);
same('["alpha","42"]', response($kernel, 'GET', '/teams/alpha/users/42')->body);
same('["account"]', response($kernel, 'GET', '/account/settings')->body);
same(404, response($kernel, 'GET', '/users/')->status);
same(404, response($kernel, 'GET', '/health/')->status);
same(404, response($kernel, 'GET', '/missing')->status);
same(404, response($kernel, 'OPTIONS', '/missing')->status);
same(405, response($kernel, 'POST', '/health')->status);
same('GET, HEAD, OPTIONS', response($kernel, 'POST', '/users/1')->headers['Allow']);
same(204, response($kernel, 'OPTIONS', '/users/1')->status);
same('GET, HEAD, OPTIONS', response($kernel, 'OPTIONS', '/users/1')->headers['Allow']);
same(202, response($kernel, 'HEAD', '/health')->status);
same(200, response($kernel, 'HEAD', '/users/1')->status);
same(405, response($kernel, 'TRACE', '/users/1')->status);
same('yes', response($kernel, 'OPTIONS', '/explicit')->headers['X-Explicit']);
same('{"hello":"world"}', response($kernel, 'POST', '/echo', '{"hello":"world"}')->body);
same('null', response($kernel, 'POST', '/echo', 'null')->body);
same(400, response($kernel, 'POST', '/echo', '{')->status);
same(400, response($kernel, 'POST', '/echo', '')->status);
same('{"status":"ok"}', response($kernel, 'GET', '/health')->body);
same('{"error":"Internal Server Error"}', response($kernel, 'GET', '/broken')->body);
same(500, response($kernel, 'GET', '/encoding')->status);

$request = new Request('POST', '/', ['page' => '2'], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_TOKEN' => 'token'], '{"x":1}');
same('2', $request->query('page'));
same('default', $request->query('missing', 'default'));
same('application/json', $request->header('content-type'));
same('token', $request->header('X-Token'));
same(['x' => 1], $request->json());
same(['x' => 1], $request->json());
same('{"x":1}', $request->body());

foreach (['relative', '/bad?query', '/bad#fragment', '/bad space', '/bad%20route', '/bad/{id', '/bad/{id}/{id}'] as $path) {
    raises(InvalidArgumentException::class, fn () => (new Router())->get($path, fn () => []));
}
raises(InvalidArgumentException::class, fn () => $router->get('/health', fn () => []));
raises(InvalidArgumentException::class, fn () => $router->get('/users/{name}', fn () => []));
raises(InvalidArgumentException::class, fn () => $router->add('TRACE', '/', fn () => []));
raises(InvalidArgumentException::class, fn () => $router->get('/invalid', 'strlen'));
raises(LogicException::class, fn () => $router->export());
raises(RuntimeException::class, fn () => Router::fromCompiled(['version' => 0]));
raises(InvalidArgumentException::class, fn () => new Response('', 99));
raises(InvalidArgumentException::class, fn () => new Response('', 200, ['X-Test' => "value\r\nInjected: true"]));
raises(InvalidArgumentException::class, fn () => new Response('', 200, ["Bad Header" => 'value']));

$cacheable = new Router();
$cacheable->get('/health', [App\Http\HealthController::class, 'show']);
$cacheable->get('/users/{id}', [App\Http\HealthController::class, 'user']);
$compiled = Router::fromCompiled($cacheable->export());
foreach ([$cacheable, $compiled] as $routes) {
    $k = new Kernel($routes);
    same('{"status":"ok"}', response($k, 'GET', '/health')->body);
    same('{"id":"42"}', response($k, 'GET', '/users/42')->body);
    same(405, response($k, 'POST', '/users/42')->status);
}

$savedServer = $_SERVER;
$savedGet = $_GET;
try {
    $_GET = ['q' => 'yes'];
    $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/health?q=yes'];
    same('/health', Request::capture()->path);
    same('yes', Request::capture()->query('q'));
    foreach (['/bad%xx', '/bad%', '/bad path', "foo", "/bad\0path"] as $uri) {
        $_SERVER['REQUEST_URI'] = $uri;
        raises(HttpException::class, fn () => Request::capture());
    }
} finally {
    $_SERVER = $savedServer;
    $_GET = $savedGet;
}

foreach ([[new Response('hello'), true], [new Response('ignored', 204), false], [new Response('ignored', 304), false], [new Response('ignored', 205), false]] as [$r, $head]) {
    ob_start();
    $r->emit($head);
    same('', ob_get_clean());
}
ob_start();
(new Response('hello'))->emit();
same('hello', ob_get_clean());

echo "Passed {$checks} checks.\n";

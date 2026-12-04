# Middleware

Middleware runs before and after a route handler. Use it for tasks such as checking a request header, rejecting a request, or adding response headers. RouteJet supports global middleware and middleware attached to individual routes, with no external packages.

## Create your own middleware

Create `app/Http/Middleware/AddPoweredBy.php`. The `App\` namespace is already autoloaded from `app/`, so there is no registration or generated class map to maintain.

```php
<?php
declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use RouteJet\Http\Middleware;
use RouteJet\Http\Request;
use RouteJet\Http\Response;

final class AddPoweredBy implements Middleware
{
    public function handle(Request $request, Closure $next): Response
    {
        // Code here runs before the handler.
        $response = $next($request);

        // Code here runs after the handler.
        return new Response(
            $response->body,
            $response->status,
            ['X-Powered-By' => 'RouteJet'] + $response->headers,
        );
    }
}
```

This example is included in the repository and is optional. Responses are immutable: return a new response to change headers, status, or body. Preserve the other response values when changing only a header. Header names are case insensitive; duplicate names with different casing are rejected. Remove an existing header before replacing it under a different spelling. Content-Length and Transfer-Encoding are managed by the server and cannot be set in response arrays.

Middleware must implement `RouteJet\Http\Middleware`, accept `(Request $request, Closure $next)`, and return a `Response`. Register concrete class names with no required constructor arguments. Instances, closures, aliases, automatic dependency injection, and middleware groups are intentionally excluded from this first version.

## Attach middleware to one route

Pass a list of class names as the third argument in `routes/api.php`:

```php
use App\Http\HealthController;
use App\Http\Middleware\AddPoweredBy;

$router->get('/health', [HealthController::class, 'show'], [AddPoweredBy::class]);
```

The same optional argument works with `head`, `post`, `put`, `patch`, `delete`, `options`, and `add`. Existing two-argument registrations continue to work.

## Register global middleware

Edit the `middleware` list in the root `config.php`:

Keep the other configuration entries, including `database`, when editing this list.

```php
return [
    'debug' => false,
    'max_body_bytes' => 1048576,
    'middleware' => [App\Http\Middleware\AddPoweredBy::class],
];
```

Global middleware runs before route matching and wraps the response, including rendered routing errors. Route middleware runs only after a handler is matched. Register a middleware globally or on a route as appropriate; registering it in both places executes it twice.

## Execution order

For global middleware `[A, B]` and route middleware `[C, D]`:

```text
A before → B before → C before → D before → handler
A after  ← B after  ← C after  ← D after  ← response
```

The handler's return value is converted into a `Response` before middleware receives it. Call `$next($request)` once to continue. Return the resulting response or a replacement. Use `try/finally` around `$next()` for cleanup that must run even when downstream code throws.

## Stop a request early

Return a response without calling `$next`:

```php
public function handle(Request $request, Closure $next): Response
{
    if ($request->header('X-Client-Version') === null) {
        return Response::json(['error' => 'X-Client-Version is required'], 400);
    }

    return $next($request);
}
```

Later middleware and the handler are skipped, and later middleware objects are not constructed. This is an example request check, not authentication. For authentication use `RouteJet\Http\Middleware\Authenticate`; see [authentication](auth.md).

## Errors, HEAD, and OPTIONS

- An `HttpException` becomes its configured status, JSON message, and headers. Production hides messages for 5xx exceptions. Unexpected exceptions are logged and become a generic 500 in production. Error responses use `Cache-Control: no-store` and a fixed JSON content type.
- Route middleware and handler exceptions unwind the route pipeline, then become responses before returning to global middleware. Route middleware's code after `$next()` does not run when downstream code throws, unless the middleware catches that exception itself.
- Exceptions from global middleware unwind the global pipeline and are rendered at the kernel boundary. Earlier global middleware does not receive that rendered error through `$next()`.
- Global middleware starts after request capture. It does not wrap bootstrap failures or invalid-path errors raised during capture.
- HEAD uses the matched HEAD route's middleware, or the GET route's middleware when falling back. The final emitter suppresses the response body.
- Automatic OPTIONS, 404, and 405 responses run through global middleware, but no route middleware. Explicit OPTIONS handlers run their own middleware normally. Automatic OPTIONS does not implement CORS.

## Route caching and PHP-FPM

Route middleware class names are included in the compiled route table. Global middleware is loaded from `config.php` and does not require a route-cache rebuild. After changing route registrations or their middleware lists, rebuild:

```sh
php routejet routes:cache
```

This feature changes the route cache format to version 2. Rebuild any older cache before serving requests. With OPcache timestamp validation disabled, reload or replace FPM workers after deploying any code or cache changes.

Routes without middleware bypass the pipeline and allocate no middleware closures or instances. Middleware is constructed only when reached and is not stored between requests. Avoid static request state and keep expensive work out of constructors. Register only the middleware an endpoint needs.

## Verify your middleware

Run the existing checks:

```sh
php tests/run.php
php tests/middleware.php
php tests/http.php
```

To test your own class, create a request and call a kernel with your middleware:

```php
require 'autoload.php';

$router = new RouteJet\Routing\Router();
$router->get('/example', static fn () => ['ok' => true]);
$kernel = new RouteJet\Http\Kernel(
    $router,
    middleware: [App\Http\Middleware\AddPoweredBy::class],
);
$response = $kernel->handle(new RouteJet\Http\Request('GET', '/example'));

if (($response->headers['X-Powered-By'] ?? null) !== 'RouteJet') {
    throw new RuntimeException('Middleware did not add its header.');
}
```

Also test rejected requests, ordering, and any response changes your class makes.

# RouteJet

A small API framework for PHP 8.2+ and PHP-FPM. No Composer installation or third-party runtime packages are required. OPcache is the recommended production PHP extension. This is an initial core, not a complete application platform.

## Run locally

```sh
php tests/run.php
php tests/middleware.php
php tests/security.php
php tests/database.php
php tests/migrations.php
php tests/http.php
php tests/auth.php
php routejet start
```

`php routejet start` runs PHP's built-in server on http://127.0.0.1:8000 (change it with `--host=` and `--port=`). It is for development only. Example endpoints:

```sh
curl http://127.0.0.1:8000/health
curl http://127.0.0.1:8000/users/42
curl -X POST http://127.0.0.1:8000/echo -H 'Content-Type: application/json' -d '{"hello":"world"}'
```

## Configuration

Edit the single root [`config.php`](config.php) file:

```php
return [
    'debug' => false,
    'max_body_bytes' => 1048576,
    'middleware' => [],
    'database' => [
        'driver' => 'sqlite',
        'sqlite' => ['path' => __DIR__ . '/var/database/routejet.sqlite'],
    ],
];
```

Bootstrap loads this PHP array directly. `debug` controls exception messages in API responses; leave it `false` in production. `max_body_bytes` bounds request bodies (1 MiB by default); match the Nginx `client_max_body_size` limit when changing it. `middleware` lists global middleware classes in execution order. Settings use native PHP values: booleans, numbers, strings, and arrays. Add project-specific keys to the same file as features need them. There is no `.env` loader, environment-variable override, or configuration cache command.

Keep the web-server document root pointed at `public/`. The configuration file stays outside that directory; only `public/index.php` is the application entry point. The supplied Nginx configuration already uses this layout. Keep actual credentials out of Git history and supply deployment-specific values in this file when deploying. When OPcache timestamp validation is disabled, reload or replace FPM workers after configuration changes.

## Routes and handlers

Register routes in `routes/api.php`. All handlers receive the request first, followed by decoded path parameters in declaration order. Parameters are strings; validate and convert identifiers inside handlers. Controllers are constructed without arguments. Returned values become JSON; return a `Response` for custom status and headers.

```php
$router->get('/users/{id}', [UserController::class, 'show']);
$router->post('/users', static function (Request $request) {
    return Response::json($request->json(), 201);
});
```

Static routes take priority. Parameter routes are grouped by their full literal prefix before the first parameter and by segment count. Longer literal prefixes take priority; within a group, registration order resolves overlapping patterns. Identical parameter shapes for the same method are rejected. Parameters occupy entire nonempty segments. Paths are case sensitive; trailing slashes are significant. Request paths are percent-decoded exactly once **before** matching, so encoded aliases use the same route and middleware. Encoded separators, backslashes, dot segments, repeated slashes, control characters, invalid UTF-8, and malformed escapes are rejected with 400; paths over 8192 bytes return 414. Parameters are already decoded: never decode them a second time. Static route declarations use unescaped paths; no Unicode normalization or canonical redirect is performed.

GET supplies a HEAD fallback; an explicit HEAD handler takes priority. Emission suppresses HEAD bodies, including errors. Known paths automatically support OPTIONS with an Allow header; this is not CORS support. An explicit OPTIONS route overrides the automatic response. Unknown paths return 404, unsupported methods on known paths return 405. Request JSON is parsed lazily and invalid or empty JSON returns 400 when requested. JSON scalars and null are accepted.

JSON responses set their own content type. Raw `Response` bodies default to `text/plain`; set an explicit header when returning a different format. Response headers reject control characters, case-insensitive duplicates, and manual Content-Length/Transfer-Encoding. The server manages response framing. See [security behavior and deployment notes](docs/security.md) for details.

## Middleware

Implement `RouteJet\Http\Middleware` with `handle(Request $request, Closure $next): Response`. Call `$next($request)` to continue, or return a response to stop the request.

Attach middleware as the optional third route argument:

```php
$router->get('/health', [HealthController::class, 'show'], [
    App\Http\Middleware\AddPoweredBy::class,
]);
```

Register global middleware in the `middleware` list in `config.php`. Lists run in registration order before the handler and unwind in reverse order afterward. Empty lists bypass the pipeline. Middleware classes are constructed without arguments only when reached.

Read [how to create your own middleware](docs/middleware.md) for complete examples, ordering, short-circuits, errors, and testing. See the [documentation index and writing guide](docs/README.md) to add your own project documentation.

## Authentication

JWT authentication is built in and off by default: register, login, refresh and logout endpoints under `/auth/`, plus an `Authenticate` middleware for protected routes.

```sh
php routejet auth:secret
php routejet migrate
printf '%s\n' 'new password' | php routejet auth:set-password ada@example.test
```

`auth:secret` prints a new signing secret to put in `config.php` (never commit it). `auth:set-password` sets a password for an existing user, reading it from standard input. Protect a route with `[Authenticate::class]`. See [the authentication guide](docs/auth.md) for configuration, endpoints, and deployment notes.

## Models and databases

Configure SQLite or MySQL in `config.php`. Connections are lazy and use PDO; enable `pdo_sqlite` or `pdo_mysql` for the selected driver. The included `App\Models\User` declares its table and writable fields:

```php
$users = new App\Models\User();
$id = $users->create(['name' => 'Ada', 'email' => 'ada@example.test']);
$user = $users->find($id);
$page = $users->query()->select('id', 'name')->orderBy('id')->limit(25)->get();
```

Create the schema before using a model. Values use bound parameters, identifiers and operators are restricted, model writes enforce a fillable list, and updates/deletes require a filter. Results are arrays; use cursors for incremental reads. See [models and databases](docs/models.md) for schema examples, security boundaries, transactions, configuration, and tests.

## Migrations

```sh
php routejet make:migration create_posts_table
# Edit the generated file, then apply pending migrations:
php routejet migrate
php routejet migrate:status
php routejet migrate:rollback
```

The same schema builder automatically generates SQLite or MySQL SQL from the driver selected in `config.php`. An initial `users` migration is included. Migration history tracks batches and checksums; rollback reverses the latest batch. Commands run explicitly during development/deployment and add no HTTP-request migration work. MySQL DDL cannot be transactionally rolled back; failed migrations block automatic retries for inspection. Read [the migration guide](docs/migrations.md) for schema helpers, failure handling, and container commands.

## Production route cache

```sh
php routejet routes:cache
php routejet routes:clear
```

Build the cache during deployment, before accepting traffic. Cached tables skip route registration and pattern construction on requests. Cache publication uses a temporary file and rename. Cached routes must use controller handlers: closures are rejected. Route middleware class names are cached too. Rebuild after route or middleware-list changes; source changes are not checked when a cache exists. Middleware support requires cache format version 2: rebuild older caches before deployment. The cache is trusted executable PHP: deploy it as read-only application code, never from request input. Only deployment tooling needs write access to `var/cache`.

## PHP-FPM

With Docker Compose installed:

```sh
php routejet routes:cache
docker compose up --build -d
docker compose exec --user www-data php php routejet migrate
curl http://127.0.0.1:8080/health
docker compose down
```

The sample stack runs Nginx and PHP-FPM with four static workers and OPcache, PDO SQLite, and PDO MySQL. It exposes only a localhost HTTP port. PHP has a writable named volume for SQLite data; source/configuration remains read-only. The framework has no third-party PHP package dependencies; Docker/Nginx are deployment tools. Native Windows PHP CLI can run the tests; use Linux containers or a Linux environment for FPM validation.

Treat the pool and memory settings as initial benchmark values. Measure active-worker private memory (or PSS accounting for shared OPcache), reserve memory for the OS, Nginx, and shared segments, then choose a worker limit within that budget. Increase concurrency while monitoring CPU, FPM queueing, downstream connections, latency, and errors. `memory_limit` is not worker RSS. Static pools keep workers ready but consume idle memory; dynamic pools may suit variable traffic better.

For immutable production deployments set `opcache.validate_timestamps=0` and reload/replace FPM workers after publishing code, configuration, and route cache. Keep timestamp validation enabled in development. Size OPcache against the actual application. Debug output is disabled by default; unexpected exceptions are logged and clients receive a generic 500. Set `'debug' => true` in `config.php` to enable exception messages during development, and keep it `false` in production. TLS termination, CORS, and general rate limiting are outside the current scope; see [authentication](docs/auth.md) for login throttling. Remove the Nginx `/__baseline` location before production.

## Performance verification

```sh
php benchmarks/router.php 100000
```

This measures warmed in-process routing only. It excludes HTTP, FPM scheduling, request bootstrap, and JSON dispatch. It prints process-wide peak allocated PHP memory, not per-request memory or worker RSS. Parameter cases share `/api` but have distinct full static prefixes. Patterns sharing the same full prefix and segment count still use a linear scan; test real route distributions with many such patterns before choosing a more complex matching structure.

For actual HTTP tests, use an external load generator such as wrk (optional development tooling):

```sh
wrk -t2 -c16 -d10s http://127.0.0.1:8080/health
wrk -t2 -c16 -d30s --latency http://127.0.0.1:8080/__baseline
wrk -t2 -c16 -d30s --latency http://127.0.0.1:8080/health
wrk -t2 -c16 -d30s --latency http://127.0.0.1:8080/users/42
wrk -t2 -c16 -d30s --latency http://127.0.0.1:8080/missing
```

Warm every endpoint before measurement; repeat at concurrency 1, 4, 16, and 64. Record PHP/Nginx versions, hardware, container limits, pool configuration, cache mode, OPcache status, CPU, worker memory, throughput, latency distribution, and socket/status errors. The missing endpoint intentionally produces 404 responses. Use a load generator that reports p95 explicitly if required; wrk's default latency output does not include p95. Run the load generator separately when it competes with server CPU. Compare cached and uncached runs under identical conditions and report medians across multiple runs. No HTTP throughput or FPM memory claims have been established yet.

PHP references: [FPM pool configuration](https://www.php.net/manual/en/install.fpm.configuration.php), [OPcache configuration](https://www.php.net/manual/en/opcache.configuration.php).

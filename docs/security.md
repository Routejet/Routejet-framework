# Security behavior

## Routing and middleware

Requests normalize percent escapes exactly once before routing. For example, `/users/%61dmin` and `/users/admin` select the same route, including its middleware. This prevents an encoded alias from falling through a protected static route into a less restrictive parameter route.

Encoded slashes or backslashes, literal backslashes, control bytes, invalid UTF-8, malformed escapes, dot segments, and duplicate slashes return 400. Paths over 8192 bytes return 414. Case and trailing slashes remain significant. `/users/%252f` represents the literal parameter `%2f`; handlers must not decode parameters again. The `Request` constructor takes a raw path, while the router's low-level `match` method expects the already normalized `Request::path`.

This changes earlier raw-path matching behavior. Endpoints that accepted encoded separators now reject them. Reload deployed code together to avoid mixed worker behavior.

## Body limits

`config.php` sets `max_body_bytes`, defaulting to 1048576 (1 MiB). Invalid Content-Length values return 400. Declared lengths above the limit return 413 before dispatch. Raw-body reads stop after the limit plus one detection byte, including chunked requests without Content-Length; oversized bodies return 413 before JSON decoding. Supplied bodies in manually constructed requests obey the same limit.

The application checks a body without Content-Length when it is read. Nginx still needs its own request-size limit because it receives and buffers requests before PHP executes. Keep `client_max_body_size`, PHP limits, and the project limit consistent. This does not replace upstream connection/time limits or deployment-specific rate limiting.

## Response headers and errors

Response header names must be HTTP tokens. Values reject control bytes except horizontal tabs. Case-insensitive duplicates are rejected. Content-Length and Transfer-Encoding are server-owned and cannot be supplied by handlers. `Response::json()` owns its Content-Type and rejects attempts to override it. Raw responses default to plain text; handlers can explicitly select another type. Emitted responses include `X-Content-Type-Options: nosniff`.

Unexpected errors return a generic JSON 500 in production. Explicit 5xx HttpException messages are also hidden unless debug is enabled. Invalid UTF-8 in exception messages cannot crash JSON error rendering. Error responses use `Cache-Control: no-store`.

The public entry point disables PHP diagnostic display before loading bootstrap/configuration, catches bootstrap exceptions and parse errors in included files, and preserves HEAD body suppression. Error details go to server logs. Keep logs outside the web root, restrict access, and avoid putting credentials in exception messages. Errors that happen before the entry point can run still require production `display_errors=Off` and `display_startup_errors=Off`; both are included in `deploy/php.ini`.

## Deployment boundaries

- The web-server document root must be `public/`, not the repository root. Configuration and source remain outside it.
- The Nginx example blocks dot-file paths and clears the FastCGI HTTP_PROXY parameter so a client Proxy header cannot become a proxy environment setting.
- The PHP service has no published host port in Compose. The example HTTP port binds to localhost.
- Application source/configuration mounts are read-only. SQLite has a separate writable volume accessible to PHP. Route caches are trusted executable PHP and must be writable only by deployment tooling.
- Docker's build context is limited to the three deployment files the image needs, excluding project configuration, caches, and Git history.
- Keep `debug` false in production, supply real configuration secrets during deployment, and keep them out of commits. Configuration stays in the single root `config.php`.

The sample `/__baseline` Nginx location exists only for performance testing; remove it from production deployments. Authentication is available and off by default; see [the authentication guide](auth.md). RouteJet has no authorization (roles or permissions).

## Database queries

The PDO builder uses bound values, validated/quoted simple identifiers, and allowlisted operators and sort directions. MySQL uses native prepares and disables multi-statements. Model writes enforce an explicit fillable list; reads hide conventional credential fields by default. Model ID helpers validate numeric IDs to avoid MySQL coercion; general filters still require application input validation. Updates/deletes require an explicit filter, which does not replace authorization. Raw PDO/SQL methods are trusted developer APIs: never interpolate request data into SQL. See [models and databases](models.md) for the complete boundaries and connection configuration.

## Verification

```sh
php tests/run.php
php tests/middleware.php
php tests/security.php
php tests/http.php
```

Security regressions cover protected encoded aliases with source and compiled routes, rejected paths, body limits, header validation, safe error rendering, and bootstrap exceptions/parse errors. HTTP checks exercise chunked requests as well as declared body lengths. These are PHP CLI and built-in-server checks; verify Nginx/PHP-FPM separately on the target Linux deployment.

References: [HTTP field-value rules](https://www.rfc-editor.org/rfc/rfc9110.html#section-5.5), [PHP input streams](https://www.php.net/manual/en/wrappers.php.php), [Nginx FastCGI configuration](https://nginx.org/en/docs/http/ngx_http_fastcgi_module.html).

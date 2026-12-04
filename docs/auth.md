# Authentication

RouteJet has built-in JWT authentication: endpoints to register, log in, refresh and log out, and an `Authenticate` middleware that protects routes. Access tokens are short-lived HS256 JWTs checked without a database lookup. Refresh tokens are long-lived, random, stored only as SHA-256 hashes, and rotated on every use. There are no packages to install. Auth answers "who is this?"; it has no roles or permissions.

## Enable authentication

Auth is off by default, so existing installs keep working.

```sh
php routejet auth:secret
```

The command prints a fresh 64-byte base64url secret. It does not write it anywhere. Put it in `config.php` at deploy time and never commit it:

```php
'auth' => [
    'enabled' => true,
    'secret' => '<printed secret>',
],
```

Then create the tables and the `password_hash` column:

```sh
php routejet migrate
```

If you use the route cache, rebuild it after changing routes or route middleware (`php routejet routes:cache`). With OPcache timestamp validation disabled, reload or replace FPM workers after changing `config.php`.

The secret is used as its base64url-decoded bytes when it decodes strictly to at least 32 bytes, otherwise as the raw string. A key under 32 bytes either way is a configuration error: auth endpoints and the middleware return a generic 500 and log the reason. A secret is never generated at runtime.

## Configuration

The `auth` block in `config.php`, with defaults:

| Key | Default | Meaning |
|---|---|---|
| `enabled` | `false` | Turns auth on. |
| `secret` | `''` | Signing secret, at least 32 bytes. |
| `issuer` | `'routejet'` | `iss` claim, checked on every token. |
| `access_ttl` | `900` | Access token lifetime in seconds (15 minutes). |
| `refresh_ttl` | `2592000` | Refresh token lifetime in seconds (30 days). |
| `leeway` | `30` | Clock skew allowed when checking `exp` and `iat` (0 to 300). |
| `login_max_attempts` | `5` | Failed logins per email and IP within the window. |
| `login_max_attempts_per_ip` | `20` | Failed logins per IP, across all emails, within the window. |
| `login_window` | `900` | Throttle window in seconds. |

The TTLs, attempt limits and window must be positive integers. An invalid value throws at load time: the config is validated at bootstrap, so every request (not only auth routes) fails with 500 until it is fixed.

## Endpoints

All bodies are JSON. Every auth response sets `Cache-Control: no-store`. The routes are registered in `routes/api.php` and handled by `app/Http/AuthController.php`, which you can change.

Register, login and refresh return the same shape: `user`, `access_token`, `token_type` (`Bearer`), `expires_in` (seconds) and `refresh_token`.

```sh
curl -X POST http://127.0.0.1:8000/auth/register -H 'Content-Type: application/json' \
  -d '{"name":"Ada","email":"ada@example.test","password":"correct horse battery"}'
```

Returns 201. The email is trimmed and lowercased. A name is 1 to 255 bytes of valid UTF-8. An existing email returns 409.

```sh
curl -X POST http://127.0.0.1:8000/auth/login -H 'Content-Type: application/json' \
  -d '{"email":"ada@example.test","password":"correct horse battery"}'
```

Returns 200. Unknown email and wrong password both return 401 `{"error":"Invalid credentials"}`, and take about the same time. Too many failures return 429 with a `Retry-After` header, without checking the password.

```sh
curl -X POST http://127.0.0.1:8000/auth/refresh -H 'Content-Type: application/json' \
  -d '{"refresh_token":"<refresh token>"}'
```

Returns 200 with a new access token and a new refresh token. The old refresh token is revoked. An unknown, expired or revoked token returns 401.

```sh
curl -X POST http://127.0.0.1:8000/auth/logout -H 'Content-Type: application/json' \
  -d '{"refresh_token":"<refresh token>"}'
```

Returns 204 whether or not the token existed.

```sh
curl -X POST http://127.0.0.1:8000/auth/logout-all -H 'Authorization: Bearer <access token>'
curl http://127.0.0.1:8000/auth/me -H 'Authorization: Bearer <access token>'
```

`logout-all` returns 204 and revokes every refresh token of the user. `me` returns 200 `{"user": {...}}`, or 401 if the user no longer exists.

Errors:

- Validation failures return 422 `{"error":"Validation failed","fields":{...}}`. A body that is not a JSON object (such as `[]` or a bare string) returns 422 with `fields.body` set to "Expected a JSON object."
- Every missing, malformed, expired or wrongly signed token returns 401 `{"error":"Unauthenticated"}` with `WWW-Authenticate: Bearer`. The reason is never sent to the client.

Passwords are 8 to 72 bytes of valid UTF-8. They are hashed with Argon2id when PHP provides it, otherwise bcrypt (cost 12). The 72-byte limit applies on every host so behavior does not change between servers. Old hashes are upgraded on login.

## Protect a route

Add `Authenticate` as route middleware in `routes/api.php`:

```php
use App\Http\ProfileController;
use RouteJet\Http\Middleware\Authenticate;

$router->get('/profile', [ProfileController::class, 'show'], [Authenticate::class]);
```

The middleware only verifies the token; it does no database lookup. In the controller:

```php
use RouteJet\Auth\Auth;

public function show(Request $request): Response
{
    $id = Auth::id($request);     // int user id from the token
    $user = Auth::user($request); // user row without password_hash, or null if deleted

    return Response::json(['id' => $id, 'user' => $user]);
}
```

`Auth::user()` loads the row on demand, at most once per request. Call it when you must be sure the user still exists.

## When auth is disabled

- `/auth/*` returns 404.
- `Authenticate` lets the request through with no user when `debug` is `true`. `Auth::id()` and `Auth::user()` return null.
- `Authenticate` returns 503 `{"error":"Authentication is disabled"}` when `debug` is `false`, and logs it. A protected route is never open in production by accident.
- Routes without the middleware are unaffected.

## Refresh tokens

Reuse detection is strict. If a refresh token that was already used is presented again, every refresh token of that user is revoked and the request returns 401. There is no grace window, so two refreshes with the same token (two tabs, or a retry after a dropped connection) sign the user out everywhere.

Clients should run one refresh at a time, and share the result with every request that is waiting on it.

## What tokens cannot do

- `logout-all` and `logout` revoke refresh tokens only. Access tokens already issued stay valid until they expire, up to `access_ttl` (15 minutes by default). Lower `access_ttl` if that is too long.
- A deleted user's access token still passes `Authenticate` until it expires. A deleted user's refresh tokens are rejected and removed on their next refresh attempt; delete the user's `refresh_tokens` rows when you delete a user (IDs may be reused on some MySQL/MariaDB versions). `Auth::user()` and `GET /auth/me` return null or 401 for them.

## Rate limiting and deployment

Login throttling counts failed logins per email and IP (`login_max_attempts`) and per IP across all emails (`login_max_attempts_per_ip`) within `login_window`. A successful login clears the email and IP counter. Counters store hashes, not raw emails or IPs. There is deliberately no account-wide limit across all IPs, because it would let anyone lock a user out by failing logins on purpose.

An IPv6 client is counted by its /64 prefix, because one host usually controls a whole /64 and could otherwise rotate addresses to get fresh counters. An IPv4-mapped IPv6 address (`::ffff:1.2.3.4`) counts as the IPv4 address, and IPv4 counts per full address. Users behind one IPv6 /64 or one IPv4 NAT therefore share the per-IP limit.

The check is best-effort under concurrency: the counter is read before the password is verified, so parallel requests can get a few extra guesses past the limit before they are blocked.

This does not stop attacks spread over many IPs. `POST /auth/register` is not rate limited at all, and every valid request runs a password hash, which is expensive. Put a limit in front of `/auth/` at the web server or a WAF. For Nginx:

```nginx
limit_req_zone $binary_remote_addr zone=auth:10m rate=5r/s;

location /auth/ {
    limit_req zone=auth burst=10 nodelay;
    # ... the usual PHP-FPM handling
}
```

`$binary_remote_addr` keys on the full IPv6 address, so this Nginx limit has the same IPv6 blind spot: a client rotating through its /64 gets a fresh bucket per address. The login throttle above buckets by /64; register has only this limit.

Throttling keys on `REMOTE_ADDR` as given, and `X-Forwarded-For` is never trusted. Behind a proxy or load balancer, configure the web server so `REMOTE_ADDR` is the real client IP (for Nginx, the `realip` module with trusted proxy addresses only). Otherwise every client shares one counter. Serve auth over TLS.

`POST /auth/register` returns 409 for an existing email, which reveals that the email is registered. This is accepted for registration without email verification. Login does not reveal it.

## Existing users

Users created before auth existed have no password and cannot log in. They also cannot register again (409). Give them a password from the command line. The password is read from standard input, never from an argument:

```sh
printf '%s\n' 'new password here' | php routejet auth:set-password ada@example.test
```

It applies the same length and hashing rules as register, then revokes every refresh token of that user and prints "Password updated. Existing sessions signed out." Access tokens already issued stay valid until they expire, up to `access_ttl`. A leading UTF-8 BOM, which Windows PowerShell adds to piped input, is removed. Note that `printf` puts the password in your shell history; type it interactively (the command waits for one line) if that matters.

Login and `auth:set-password` compare lowercased emails. The migration does not rewrite existing emails, because that could break the unique index. If you have mixed-case emails, lowercase them yourself first.

## Verify

```sh
php tests/auth.php
```

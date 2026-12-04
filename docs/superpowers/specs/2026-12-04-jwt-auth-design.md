# JWT authentication: design

Date: 2026-12-04
Status: draft, awaiting approval

## Intent

RouteJet needs built-in authentication for API clients: endpoints to register, log in, refresh and log out, plus a middleware that protects routes. It uses JWT access tokens. The owner's priority is that it is hard to attack. It must stay dependency-free like the rest of the framework (no Composer, no JWT library). A `config.php` switch turns auth on or off.

## Goals

- `POST /auth/register`, `POST /auth/login`, `POST /auth/refresh`, `POST /auth/logout`, `POST /auth/logout-all`, `GET /auth/me`.
- An `Authenticate` middleware that can be attached to any route with the existing route middleware argument.
- Controllers can read the signed-in user from the request.
- `config.php` gets an `auth` section with `enabled`, the signing secret and token lifetimes.
- Strong defaults: modern password hashing, short-lived signed access tokens, rotated refresh tokens with reuse detection, login rate limiting, no user enumeration on login.

## Non-goals

- Roles, permissions or policies (authorization). The middleware answers only "who is this?".
- Email verification, password reset, OAuth/social login, 2FA.
- Cookie/session auth or CSRF handling. Tokens travel in the `Authorization` header and JSON bodies.
- Asymmetric JWT algorithms (RS256/ES256). Only HS256.
- Rate limiting on endpoints other than login.

## Anti-goals (it fails even if it "works")

- Accepting a token signed with a different algorithm, `alg: none`, or a wrong/empty secret.
- Leaking whether an email is registered through login responses or timing.
- Storing passwords or refresh tokens in recoverable form.
- Auth being silently off in production.
- A new dependency, or slowing down routes that don't use auth.

## Constraints from the existing code

- Middleware is registered by class name and built with no constructor arguments (`Pipeline::step`). It must reach its configuration through a static registry, like `Database::connection()` does today.
- `Request` has no place for per-request data. A small immutable addition is needed so middleware can pass the user along through `$next($request)`.
- Routes can be compiled to a cache, so auth routes must be controller handlers, not closures.
- `users` has only `name` and `email`. Projects may already have run the create-users migration, so a new migration adds the password column; the existing one is not edited.
- The schema builder has no float or JSON types. `timestamp` is TEXT on SQLite and DATETIME on MySQL, so expiry times are stored as `bigInteger` Unix seconds for simple, portable comparisons.
- `Model` hides `password_hash` from reads, and `Query::cursor()` strips hidden columns even when selected by name. `App\Models\User` also doesn't allow `password_hash` to be written. Auth code therefore uses `Database::connection()->table('users')` directly for anything touching the hash, and removes `password_hash` itself before returning a user.

## Approaches considered

1. **Long-lived access JWT only.** Simplest. Logout can't cancel a token, and a stolen token works until it expires. Rejected: doesn't meet "people should not be able to hack it".
2. **Short access JWT plus rotated refresh token (chosen).** The access JWT lives about 15 minutes and is verified without a database lookup. A long-lived opaque refresh token is stored hashed in the database, swapped on each use, and deleted on logout. Reusing an old refresh token cancels all of that user's refresh tokens. This is the common pattern for serious APIs.
3. **JWT checked against the database on every request.** Instant logout, but every request hits the database, which removes the point of using JWT. Rejected.

The owner picked option 2.

## Design

### Configuration (`config.php`)

```php
'auth' => [
    'enabled' => true,
    // At least 32 random bytes. Generate with: php routejet auth:secret
    'secret' => '',
    'issuer' => 'routejet',
    'access_ttl' => 900,          // seconds (15 minutes)
    'refresh_ttl' => 2592000,     // seconds (30 days)
    'leeway' => 30,               // clock skew allowed when checking exp/iat
    'login_max_attempts' => 5,    // failed logins per email+IP ...
    'login_max_attempts_per_ip' => 20, // failed logins per IP across all emails ...
    'login_window' => 900,        // ... within this many seconds
],
```

- When `enabled` is true, the key is the base64url-decoded bytes if the secret decodes strictly to at least 32 bytes, otherwise the raw string; a key shorter than 32 bytes either way is a configuration error: auth endpoints and the middleware fail with a generic 500 and a logged reason. No fallback secret is ever generated at runtime.
- New CLI command `php routejet auth:secret` prints a fresh 64-byte base64url secret. It does not write to `config.php`.
- `bootstrap/app.php` passes `$config['auth']` and `$config['debug']` to a static `RouteJet\Auth\Auth::configure()`. If not configured explicitly, `Auth` loads `config.php` lazily, the same way `Database` does.

### What "disabled" means

- `/auth/*` endpoints return 404.
- `Authenticate` middleware:
  - with `debug => true`: lets the request through with no user attached (development convenience);
  - with `debug => false`: fails closed with a 503 "Authentication is disabled" (and a log line), so a protected route can never be open in production by accident.
- Routes without the middleware are unaffected, so projects that don't use auth can run in production with auth disabled.

This refines the earlier proposal ("refuse to start"), which would have stopped every production app that doesn't use auth at all.

### Request user

- `Request` gains immutable attributes: `withAttribute(string $name, mixed $value): self` returns a clone, `attribute(string $name, mixed $default = null): mixed` reads.
- `Authenticate` verifies the JWT only, with **no database lookup**, which is the point of option 2. It sets attribute `auth.claims` (the verified claims), then calls `$next($requestWithClaims)`.
- Helper `RouteJet\Auth\Auth::id(Request $request): ?int` returns the user id from the claims.
- Helper `Auth::user(Request $request): ?array` loads the user row on demand, at most once per request, without `password_hash`. It returns null if the user no longer exists.
- `GET /auth/me` uses `Auth::user()` and returns 401 if the user was deleted.
- *Builder's call:* a deleted user's access token keeps passing the middleware until it expires (at most `access_ttl`, 15 minutes). A deleted user's refresh tokens are rejected and removed on their next refresh attempt; delete the user's `refresh_tokens` rows when you delete a user (IDs may be reused on some MySQL/MariaDB versions). Controllers that must be sure the user still exists call `Auth::user()`.

### JWT (in-house, `RouteJet\Auth\Jwt`)

- Format: `base64url(header).base64url(payload).base64url(signature)`, HS256 via `hash_hmac('sha256', ..., $secret, true)`.
- Header is fixed `{"alg":"HS256","typ":"JWT"}`. On verify, the decoded header must be exactly that (`alg === 'HS256'`, no `kid`, `jku`, `x5u` or other keys honoured).
- Claims issued: `iss`, `sub` (user id as string), `iat`, `exp`, `jti` (16 random bytes, hex), `typ: "access"`.
- Verify steps, all must pass: exactly three non-empty parts; strict base64url (no padding, no other characters) on each; token length under 4096 bytes; signature compared with `hash_equals`; header as above; payload decodes as a JSON object; `typ === 'access'`; `iss` matches config; `exp` is an integer and `now < exp + leeway`; `iat` is an integer and `iat <= now + leeway`; `sub` is a non-empty digit string.
- The signature check happens before any claim is trusted.
- Any failure becomes 401 with the same body `{"error":"Unauthenticated"}` and a `WWW-Authenticate: Bearer` header. The reason is never returned to the client.

### Passwords

- Hash with `PASSWORD_ARGON2ID` when PHP provides it, else `PASSWORD_BCRYPT` (cost 12). `password_hash` adds a random salt per password.
- Password rules: 8 to 72 bytes (72 is bcrypt's limit; applied always so behaviour doesn't change between servers), valid UTF-8.
- On successful login, `password_needs_rehash` upgrades old hashes.
- Login with an unknown email still runs `password_verify` against a fixed dummy hash, so timing doesn't reveal which emails exist.

### Refresh tokens

- Value: 32 bytes from `random_bytes`, base64url. Returned to the client once; only `hash('sha256', $token)` is stored.
- Table `refresh_tokens`: `id`, `user_id` (bigInteger, indexed), `token_hash` (string 64, unique), `expires_at` (bigInteger), `revoked_at` (bigInteger, nullable), `created_at` (bigInteger).
- `POST /auth/refresh` with `{"refresh_token": "..."}`, inside one transaction:
  - not found or expired: 401;
  - found but already revoked (reuse of a rotated token): revoke every refresh token of that user, 401;
  - valid: mark it revoked, issue a new refresh token and a new access token.
- Concurrent refreshes (*builder's call*): reuse detection is strict, with no grace window. Two refreshes with the same token, for example from two tabs or a retry after a network drop, sign the user out everywhere. This is the safer default. The docs tell client authors to run one refresh at a time and to share the result.
- `POST /auth/logout` with `{"refresh_token": "..."}` revokes that token. It returns 204 whether or not the token existed.
- `POST /auth/logout-all` requires a valid access token and revokes all of the user's refresh tokens. Access tokens already issued remain valid until they expire (at most `access_ttl`).

### Login rate limiting

- Table `auth_attempts`: `id`, `key_hash` (string 64, unique), `attempts` (integer), `window_start` (bigInteger, indexed for cleanup).
- Two counters per failed login (*builder's call*), keyed by a hash so the raw email and IP are not stored. "IP" is `REMOTE_ADDR` normalized: IPv6 keys on its /64 (one host can rotate through a whole /64), IPv4-mapped IPv6 (`::ffff:a.b.c.d`) keys as the IPv4 address, IPv4 keys on the full address, anything unparsable is used as given.
  - email+IP: `sha256("e|" . lowercased email . "|" . IP)`, limit `login_max_attempts` (default 5). This slows password guessing against one account.
  - IP alone: `sha256("i|" . IP)`, limit `login_max_attempts_per_ip` (default 20, new config key). This slows one IP trying a password across many emails (credential stuffing).
- There is deliberately no account-wide limit across all IPs, because it would let anyone lock a victim out by failing logins on purpose. Attacks spread over many IPs are left to deployment-level protection (WAF or Nginx `limit_req`), and the docs say so.
- Each failed login increments both counters, resetting a counter when its window has passed. When either counter reaches its limit within `login_window`, login returns 429 with `Retry-After`, without checking the password. A successful login deletes the email+IP row only.
- Cleanup (*builder's call*): every failed login also deletes rows whose window ended more than `login_window` ago. Growth is bounded by the per-IP limit, so one IP can add at most about 20 rows per window.
- `REMOTE_ADDR` is used as given. Behind a proxy, the web server must set it to the real client IP (this goes in the docs). `X-Forwarded-For` is not trusted.

### Endpoints

All request and response bodies are JSON. Auth responses carry `Cache-Control: no-store`.

| Endpoint | Body | Success |
|---|---|---|
| `POST /auth/register` | `name`, `email`, `password` | 201 `{user, access_token, token_type: "Bearer", expires_in, refresh_token}` |
| `POST /auth/login` | `email`, `password` | 200, same shape |
| `POST /auth/refresh` | `refresh_token` | 200, same shape |
| `POST /auth/logout` | `refresh_token` | 204 |
| `POST /auth/logout-all` | none; needs `Authorization: Bearer` | 204 |
| `GET /auth/me` | none; needs `Authorization: Bearer` | 200 `{user}` |

- Email is trimmed, lowercased and checked with `FILTER_VALIDATE_EMAIL`, at most 255 bytes. Name: 1 to 255 bytes of valid UTF-8 after trimming.
- Validation errors: 422 `{"error": "...", "fields": {...}}`.
- Register with an existing email: 409. This does reveal that the email exists; that is accepted for registration (unavoidable without email verification) and documented.
- Wrong email or password: 401 `{"error":"Invalid credentials"}`, identical for both cases.

### Files

- `src/Auth/Auth.php`: static config registry, `user()` helper, secret validation.
- `src/Auth/Jwt.php`: encode/verify.
- `src/Auth/PasswordHasher.php`, `src/Auth/RefreshTokens.php`, `src/Auth/LoginThrottle.php`.
- `src/Http/Middleware/Authenticate.php` (framework-owned, so it's available without copying into `app/`).
- `app/Http/AuthController.php`: the six endpoints (in `app/` so projects can change the responses).
- `routes/api.php`: registers the auth routes.
- Migration `..._add_auth_tables.php`: adds nullable `password_hash` to `users`; creates `refresh_tokens` and `auth_attempts`. `down()` drops the two tables and the column.
- `routejet`: `auth:secret` command, plus `auth:set-password <email>` (*builder's call*), which reads the new password from standard input and sets it with the same hashing rules, then revokes every refresh token of the user (access tokens stay valid up to `access_ttl`). Users created before auth existed have a NULL `password_hash`, can't log in, and can't re-register (409). This command is how an admin gives them a password. Login compares lowercased emails. The migration does not rewrite existing emails, because doing so could break the unique index. The docs tell owners to lowercase them themselves if needed.
- `routejet`: usage line.
- `config.php`: `auth` section with `enabled => false` and an empty secret, so existing installs keep working until they opt in.
- `Request`: attributes.
- Docs: new `docs/auth.md`, README links and the test list, and the "no authentication" lines in `docs/security.md` and `docs/middleware.md` updated.
- Tests: `tests/auth.php` covering JWT tampering (changed payload, `alg: none`, `alg: HS512`, wrong secret, expired, wrong issuer, malformed base64), the full register/login/refresh/logout flow on SQLite, refresh-token reuse revoking all tokens, rate limiting, disabled-mode behaviour in debug and production, and `Request` attributes. HTTP-level checks are added to `tests/http.php`.

## Builder's calls

- Exact JSON error messages beyond those listed.
- Internal class APIs, as long as the public surfaces above stay.
- Cleaning up expired refresh tokens and stale attempt rows: do it opportunistically (delete expired rows for the same user on refresh), no cron needed.

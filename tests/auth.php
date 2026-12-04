<?php
declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';

use RouteJet\Auth\Auth;
use RouteJet\Auth\InvalidTokenException;
use RouteJet\Auth\Jwt;
use RouteJet\Auth\LoginThrottle;
use RouteJet\Auth\PasswordHasher;
use RouteJet\Auth\RefreshTokens;
use RouteJet\Auth\Users;
use RouteJet\Database\Database;
use RouteJet\Database\Schema\Schema;
use RouteJet\Http\HttpException;
use RouteJet\Http\Kernel;
use RouteJet\Http\Middleware\Authenticate;
use RouteJet\Http\Request;
use RouteJet\Routing\Router;

$checks = 0;
function check(bool $condition, string $message): void
{
    global $checks;
    $checks++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$request = new Request('GET', '/x', server: ['REMOTE_ADDR' => '203.0.113.9']);
$withUser = $request->withAttribute('auth.claims', ['sub' => '7']);
check($request->attribute('auth.claims') === null, 'withAttribute must not mutate the original');
check($withUser->attribute('auth.claims') === ['sub' => '7'], 'attribute must be readable on the clone');
check($withUser->attribute('missing', 'd') === 'd', 'default must be returned');
check($request->ip() === '203.0.113.9' && (new Request('GET', '/'))->ip() === '', 'ip() reads REMOTE_ADDR');

// --- JWT access tokens ---
function b64(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function forge(array $header, array $claims, string $secret): string
{
    $signingInput = b64(json_encode($header)) . '.' . b64(json_encode($claims));
    $algo = ['HS256' => 'sha256', 'HS512' => 'sha512'][$header['alg'] ?? ''] ?? null;
    return $signingInput . '.' . ($algo === null ? '' : b64(hash_hmac($algo, $signingInput, $secret, true)));
}

function expect401(callable $callback, string $message): void
{
    try {
        $callback();
    } catch (HttpException $exception) {
        check($exception->status === 401 && $exception->getMessage() === 'Unauthenticated'
            && $exception->headers === ['WWW-Authenticate' => 'Bearer'], $message . ' (wrong 401 shape)');
        return;
    }
    check(false, $message);
}

$secret = str_repeat('k', 32);
Auth::configure(['enabled' => true, 'secret' => $secret]);
Auth::useClock(fn () => 1_000_000);
$claims = ['iss' => 'routejet', 'sub' => '7', 'iat' => 1_000_000, 'exp' => 1_000_900, 'jti' => 'abc', 'typ' => 'access'];
$jwtHeader = ['alg' => 'HS256', 'typ' => 'JWT'];

$issued = Auth::issueAccessToken(7);
$token = $issued['access_token'];
check($issued['token_type'] === 'Bearer' && $issued['expires_in'] === 900, 'issued token shape');
check(Auth::verifyAccessToken($token)['sub'] === '7', 'issued token must round-trip');
check(Auth::verifyAccessToken(forge($jwtHeader, $claims, $secret))['sub'] === '7', 'forged valid token must pass');

[$h, $p, $s] = explode('.', $token);
$tampered = $h . '.' . substr($p, 0, 5) . ($p[5] === 'A' ? 'B' : 'A') . substr($p, 6) . '.' . $s;
expect401(fn () => Auth::verifyAccessToken($tampered), 'tampered payload must fail');
expect401(fn () => Auth::verifyAccessToken(forge(['alg' => 'none', 'typ' => 'JWT'], $claims, $secret)), 'alg none must fail');
expect401(fn () => Auth::verifyAccessToken(rtrim(forge(['alg' => 'none', 'typ' => 'JWT'], $claims, $secret), '.')), 'alg none without dot must fail');
expect401(fn () => Auth::verifyAccessToken(forge(['alg' => 'HS512', 'typ' => 'JWT'], $claims, $secret)), 'HS512 must fail');
expect401(fn () => Auth::verifyAccessToken(forge($jwtHeader + ['kid' => 'x'], $claims, $secret)), 'extra header key must fail');
expect401(fn () => Auth::verifyAccessToken(forge($jwtHeader, $claims, str_repeat('x', 32))), 'wrong secret must fail');

Auth::useClock(fn () => 1_000_000 + 900 + 30);
expect401(fn () => Auth::verifyAccessToken($token), 'expired token beyond leeway must fail');
Auth::useClock(fn () => 1_000_000 + 900 + 29);
check(Auth::verifyAccessToken($token)['sub'] === '7', 'token within leeway must pass');
Auth::useClock(fn () => 1_000_000 - 31);
expect401(fn () => Auth::verifyAccessToken($token), 'token issued in the future beyond leeway must fail');
Auth::useClock(fn () => 1_000_000);

foreach ([['iss', 'other'], ['typ', 'refresh'], ['sub', '0'], ['sub', 7], ['sub', '7a'], ['sub', '99999999999999999999'],
          ['sub', '9999999999999999999'], ['exp', '1000900'], ['iat', 1_000_000.5]] as [$key, $value]) {
    expect401(fn () => Auth::verifyAccessToken(forge($jwtHeader, [$key => $value] + $claims, $secret)), "claim {$key} must be rejected");
}
$noExp = $claims;
unset($noExp['exp']);
expect401(fn () => Auth::verifyAccessToken(forge($jwtHeader, $noExp, $secret)), 'missing exp must fail');
expect401(fn () => Auth::verifyAccessToken(forge($jwtHeader, [], $secret)), 'empty payload must fail');

expect401(fn () => Auth::verifyAccessToken($h . '.' . $p), 'two parts must fail');
expect401(fn () => Auth::verifyAccessToken($token . '.' . $s), 'four parts must fail');
expect401(fn () => Auth::verifyAccessToken($token . '='), 'padding must fail');
expect401(fn () => Auth::verifyAccessToken($h . '.' . $p . '.+' . substr($s, 1)), 'plus must fail');
expect401(fn () => Auth::verifyAccessToken($h . '.' . $p . '.' . substr($s, 0, -1) . chr(ord($s[-1]) ^ 1)), 'non-canonical or altered signature must fail');
expect401(fn () => Auth::verifyAccessToken($token . str_repeat('A', 5000 - strlen($token))), '5000-byte token must fail');
expect401(fn () => Auth::verifyAccessToken(''), 'empty token must fail');

$bearer = fn (?string $value) => new Request('GET', '/', server: $value === null ? [] : ['HTTP_AUTHORIZATION' => $value]);
$authenticated = Auth::authenticate($bearer('bearer ' . $token));
check($authenticated->attribute('auth.claims')['sub'] === '7', 'lowercase bearer must pass');
check(Auth::id($authenticated) === 7 && Auth::id($bearer('Bearer ' . $token)) === null, 'Auth::id reads the claims');
check(Auth::id(Auth::authenticate($bearer('Bearer ' . $token))) === 7, 'Bearer must pass');
foreach (['Bearer  ' . $token, 'Bearer ' . $token . ' ' . $token, 'Basic abc', null, 'Bearer ', 'Bearer ' . $token . "\n"] as $value) {
    expect401(fn () => Auth::authenticate($bearer($value)), 'Authorization ' . var_export($value, true) . ' must fail');
}
$unauthenticated = Auth::unauthenticated();
check($unauthenticated->status === 401 && $unauthenticated->headers === ['WWW-Authenticate' => 'Bearer'], 'unauthenticated() builds the 401');

Auth::configure(['enabled' => true, 'secret' => 'short']);
try {
    Auth::secret();
    check(false, 'short secret must throw');
} catch (RuntimeException $exception) {
    check($exception->getMessage() === 'Auth secret must be at least 32 bytes.' && !str_contains($exception->getMessage(), 'short'), 'short secret message');
}
$raw = random_bytes(32);
Auth::configure(['enabled' => true, 'secret' => b64($raw)]);
check(Auth::secret() === $raw, 'base64url secret must be decoded');
Auth::configure(['enabled' => true, 'secret' => b64(random_bytes(64))]);
check(strlen(Auth::secret()) === 64, 'auth:secret-sized secret must be decoded');
check(Auth::config('issuer') === 'routejet' && Auth::config('access_ttl') === 900 && Auth::config('leeway') === 30
    && Auth::config('refresh_ttl') === 2592000 && Auth::config('login_window') === 900, 'config defaults');
check(Auth::enabled() && !Auth::debug(), 'enabled and debug flags');
Auth::configure([], true);
check(!Auth::enabled() && Auth::debug(), 'disabled by default');

$exceptionThrown = false;
try {
    Jwt::decode('a.b.c', $secret);
} catch (InvalidTokenException) {
    $exceptionThrown = true;
}
check($exceptionThrown, 'Jwt::decode throws InvalidTokenException');
check(Jwt::decode(Jwt::encode(['a' => 1], $secret), $secret) === ['a' => 1], 'Jwt round-trip');

Auth::reset();
check(Auth::config('issuer') === 'routejet' && abs(Auth::now() - time()) <= 1, 'reset reloads config.php lazily and the real clock');

$router = (new Router())->get('/private', fn (Request $request) => ['id' => Auth::id($request)], [Authenticate::class]);
$kernel = new Kernel($router);
$secretKey = str_repeat('k', 32);

Auth::configure(['enabled' => true, 'secret' => $secretKey]);
$accessToken = Auth::issueAccessToken(7)['access_token'];
$response = $kernel->handle(new Request('GET', '/private', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $accessToken]));
check($response->status === 200 && $response->body === '{"id":7}', 'middleware passes a valid token through');
$response = $kernel->handle(new Request('GET', '/private'));
check($response->status === 401 && $response->body === '{"error":"Unauthenticated"}'
    && ($response->headers['WWW-Authenticate'] ?? null) === 'Bearer', 'middleware rejects a missing token with 401');

Auth::configure(['enabled' => false], true);
$response = $kernel->handle(new Request('GET', '/private'));
check($response->status === 200 && $response->body === '{"id":null}', 'disabled with debug passes through');

Auth::configure(['enabled' => false], false);
$response = $kernel->handle(new Request('GET', '/private'));
check($response->status === 503 && $response->body === '{"error":"Authentication is disabled"}'
    && ($response->headers['Cache-Control'] ?? null) === 'no-store', 'disabled without debug refuses with 503');

// --- Passwords, users and refresh tokens ---
Database::configure(['driver' => 'sqlite', 'sqlite' => ['path' => ':memory:']]);
$connection = Database::connection();
$schema = new Schema($connection);
(require dirname(__DIR__) . '/database/migrations/2026_12_02_000001_create_users_table.php')->up($schema);
(require dirname(__DIR__) . '/database/migrations/2026_12_04_000001_add_auth_tables.php')->up($schema);
$clockNow = 1_800_000_000;
Auth::configure(['enabled' => true, 'secret' => str_repeat('k', 32)], false, $connection);
Auth::useClock(static function () use (&$clockNow): int { return $clockNow; });

$message = 'Password must be 8 to 72 bytes of valid UTF-8.';
foreach (['short', str_repeat('a', 73), "\xff" . str_repeat('a', 9), 12345678, ['x']] as $badPassword) {
    check(PasswordHasher::validate($badPassword) === $message, 'invalid password must be rejected: ' . var_export($badPassword, true));
}
check(PasswordHasher::validate(str_repeat('a', 72)) === null, '72-byte password is valid');
$passwordHash = PasswordHasher::hash('correct horse');
check(PasswordHasher::verify('correct horse', $passwordHash), 'correct password verifies');
check(!PasswordHasher::verify('wrong', $passwordHash), 'wrong password fails');
check(PasswordHasher::verify('x', null) === false, 'null hash verifies false via the dummy hash');
check(str_starts_with($passwordHash, '$argon2id$') || str_starts_with($passwordHash, '$2y$12$'), 'hash uses argon2id or bcrypt cost 12');
check(!PasswordHasher::needsRehash($passwordHash), 'fresh hash needs no rehash');
check(PasswordHasher::needsRehash(password_hash('x', PASSWORD_BCRYPT, ['cost' => 4])), 'weak hash needs rehash');

$users = new Users($connection);
$adaId = $users->create('Ada', 'ada@example.com', $passwordHash);
check($adaId >= 1, 'create returns the new id');
$found = $users->findByEmail('ADA@EXAMPLE.COM');
check($found !== null && (int) $found['id'] === $adaId && $found['password_hash'] === $passwordHash, 'findByEmail lowercases and includes password_hash');
check($users->findByEmail('nobody@example.com') === null, 'findByEmail returns null for unknown emails');
$byId = $users->find($adaId);
check($byId !== null && $byId['email'] === 'ada@example.com' && !array_key_exists('password_hash', $byId), 'find omits password_hash');
check($users->find(999) === null, 'find returns null for unknown ids');
check(!array_key_exists('password_hash', $users->public($found)) && $users->public($found)['name'] === 'Ada', 'public strips password_hash');
$users->setPasswordHash($adaId, 'new-hash');
check($users->findByEmail('ada@example.com')['password_hash'] === 'new-hash', 'setPasswordHash stores the hash');
$users->setPasswordHash($adaId, $passwordHash);

$refreshTokens = new RefreshTokens($connection);
$raw = $refreshTokens->issue($adaId);
check(preg_match('/^[A-Za-z0-9_-]{43}$/D', $raw) === 1, 'refresh token is 32 bytes base64url');
$rows = $connection->table('refresh_tokens')->get();
check(count($rows) === 1, 'issue stores one row');
$row = $rows[0];
check(!in_array($raw, array_map('strval', $row), true) && !str_contains(json_encode($row), $raw), 'raw token is never stored');
check($row['token_hash'] === hash('sha256', $raw), 'token_hash is sha256 of the raw token');
check((int) $row['expires_at'] === $clockNow + Auth::config('refresh_ttl') && (int) $row['created_at'] === $clockNow
    && $row['revoked_at'] === null, 'issue stores expiry, creation time and no revocation');

function expectUnauthenticated(Closure $callback, string $message): void
{
    try {
        $callback();
    } catch (HttpException $exception) {
        check($exception->status === 401, $message . ' (status)');
        return;
    }
    check(false, $message);
}

$rotated = $refreshTokens->rotate($raw);
check($rotated['user_id'] === $adaId && is_string($rotated['refresh_token']) && $rotated['refresh_token'] !== $raw, 'rotate returns a new token');
$oldRow = $connection->table('refresh_tokens')->where('token_hash', hash('sha256', $raw))->first();
check($oldRow['revoked_at'] !== null && (int) $oldRow['revoked_at'] === $clockNow, 'rotate revokes the old token');
expectUnauthenticated(fn () => $refreshTokens->rotate($raw), 'reusing a rotated token gives 401');
check($connection->table('refresh_tokens')->where('user_id', $adaId)->where('revoked_at', null)->count() === 0, 'reuse revokes every token of the user, and stays committed');
expectUnauthenticated(fn () => $refreshTokens->rotate($rotated['refresh_token']), 'the new token is revoked after reuse');
expectUnauthenticated(fn () => $refreshTokens->rotate('not-a-real-token'), 'unknown token gives 401');

$expiring = $refreshTokens->issue($adaId);
$clockNow += Auth::config('refresh_ttl');
expectUnauthenticated(fn () => $refreshTokens->rotate($expiring), 'expired token gives 401');
$clockNow -= Auth::config('refresh_ttl');

// Race: the conditional update succeeds once only.
$racing = $refreshTokens->issue($adaId);
$racingId = (int) $connection->table('refresh_tokens')->where('token_hash', hash('sha256', $racing))->first()['id'];
check($refreshTokens->markRotated($racingId) === true, 'markRotated succeeds on the first update');
check($refreshTokens->markRotated($racingId) === false, 'markRotated fails when another request already rotated');

// Losing the race inside rotate is treated as reuse.
$raceLoser = new class($connection) extends RefreshTokens {
    public function markRotated(int $id): bool
    {
        parent::markRotated($id);
        return false;
    }
};
$fresh = $refreshTokens->issue($adaId);
expectUnauthenticated(fn () => $raceLoser->rotate($fresh), 'a lost race gives 401');
check($connection->table('refresh_tokens')->where('user_id', $adaId)->where('revoked_at', null)->count() === 0, 'a lost race revokes all tokens');

$bobId = $users->create('Bob', 'bob@example.com', $passwordHash);
$bobToken = $refreshTokens->issue($bobId);
$refreshTokens->issue($bobId);
$connection->table('users')->where('id', $bobId)->delete();
expectUnauthenticated(fn () => $refreshTokens->rotate($bobToken), 'a deleted user\'s token gives 401');
check($connection->table('refresh_tokens')->where('user_id', $bobId)->count() === 0, 'a deleted user\'s rows are removed');

$before = $connection->table('refresh_tokens')->count();
$refreshTokens->revoke('unknown-token');
check($connection->table('refresh_tokens')->count() === $before, 'revoke of an unknown token is a no-op');
$logoutToken = $refreshTokens->issue($adaId);
$refreshTokens->revoke($logoutToken);
expectUnauthenticated(fn () => $refreshTokens->rotate($logoutToken), 'a logged-out token cannot rotate');
Auth::useClock(null);

// Login throttle.
Auth::configure(['enabled' => true, 'secret' => $secret], false, $connection);
$throttleNow = 2_000_000;
Auth::useClock(function () use (&$throttleNow) { return $throttleNow; });
$throttle = new LoginThrottle($connection);
for ($i = 0; $i < 4; $i++) {
    $throttle->fail('a@x.test', '1.1.1.1');
}
check($throttle->retryAfter('a@x.test', '1.1.1.1') === null, '4 failures do not block');
$throttle->fail('A@x.test', '1.1.1.1');
check($throttle->retryAfter('a@x.test', '1.1.1.1') === 900, '5th failure blocks for the full window');
$throttleNow += 100;
check($throttle->retryAfter('a@x.test', '1.1.1.1') === 800, 'retryAfter counts down');
$throttleNow -= 100;
check($throttle->retryAfter('a@x.test', '2.2.2.2') === null, 'same email from another IP is allowed');
check($throttle->retryAfter('b@x.test', '1.1.1.1') === null, 'another email from the same IP is allowed');
for ($i = 0; $i < 14; $i++) {
    $throttle->fail("u{$i}@x.test", '1.1.1.1');
}
check($throttle->retryAfter('zz@x.test', '1.1.1.1') === null, '19 failures from the IP do not block it');
$throttle->fail('last@x.test', '1.1.1.1');
check($throttle->retryAfter('zz@x.test', '1.1.1.1') === 900, '20 failures from the IP block it');
$throttle->clear('a@x.test', '1.1.1.1');
check($throttle->retryAfter('a@x.test', '1.1.1.1') === 900, 'clear does not reset the per-IP counter');
check($connection->table('auth_attempts')->where('key_hash', hash('sha256', 'e|a@x.test|1.1.1.1'))->first() === null, 'clear deletes the email+IP row');
foreach ($connection->table('auth_attempts')->get() as $row) {
    check(strlen($row['key_hash']) === 64 && !str_contains($row['key_hash'], 'x.test') && !str_contains($row['key_hash'], '1.1.1.1'), 'rows hold only hashes');
}
$throttleNow += 900;
check($throttle->retryAfter('a@x.test', '1.1.1.1') === null && $throttle->retryAfter('zz@x.test', '1.1.1.1') === null, 'blocks end after the window');
$throttle->fail('a@x.test', '1.1.1.1');
check((int) $connection->table('auth_attempts')->where('key_hash', hash('sha256', 'e|a@x.test|1.1.1.1'))->first()['attempts'] === 1, 'an expired window restarts the counter');
// Cleanup of rows older than 2 windows.
$connection->table('auth_attempts')->insert(['key_hash' => str_repeat('0', 64), 'attempts' => 1, 'window_start' => $throttleNow - 1801]);
$connection->table('auth_attempts')->insert(['key_hash' => str_repeat('1', 64), 'attempts' => 1, 'window_start' => $throttleNow - 1800]);
$throttle->fail('c@x.test', '3.3.3.3');
check($connection->table('auth_attempts')->where('key_hash', str_repeat('0', 64))->first() === null, 'rows older than 2 windows are deleted');
check($connection->table('auth_attempts')->where('key_hash', str_repeat('1', 64))->first() !== null, 'rows exactly 2 windows old are kept');
Auth::useClock(null);

echo "Passed {$checks} auth checks.\n";

<?php
declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';

use RouteJet\Auth\Auth;
use RouteJet\Auth\InvalidTokenException;
use RouteJet\Auth\Jwt;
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

echo "Passed {$checks} auth checks.\n";

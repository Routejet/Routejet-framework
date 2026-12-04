<?php
declare(strict_types=1);

namespace RouteJet\Auth;

use RouteJet\Database\Connection;
use RouteJet\Database\Database;
use RouteJet\Http\HttpException;
use RouteJet\Http\Request;

/** Static auth registry: configuration, clock, and stateless access tokens. */
final class Auth
{
    private const DEFAULTS = [
        'enabled' => false,
        'secret' => '',
        'issuer' => 'routejet',
        'access_ttl' => 900,
        'refresh_ttl' => 2592000,
        'leeway' => 30,
        'login_max_attempts' => 5,
        'login_max_attempts_per_ip' => 20,
        'login_window' => 900,
    ];

    private static ?array $config = null;
    private static bool $debug = false;
    private static ?Connection $connection = null;
    private static ?\Closure $clock = null;
    /** @var \WeakMap<Request, array{user: ?array}>|null */
    private static ?\WeakMap $users = null;

    public static function configure(#[\SensitiveParameter] array $config, bool $debug = false, ?Connection $connection = null): void
    {
        self::$config = self::validate(array_replace(self::DEFAULTS, $config));
        self::$debug = $debug;
        self::$connection = $connection;
        self::$clock = null;
        self::$users = null;
    }

    /** Forget everything; the next use reloads the root config.php. For tests. */
    public static function reset(): void
    {
        self::$config = null;
        self::$debug = false;
        self::$connection = null;
        self::$clock = null;
        self::$users = null;
    }

    public static function enabled(): bool
    {
        return self::load()['enabled'];
    }

    public static function debug(): bool
    {
        self::load();
        return self::$debug;
    }

    public static function config(string $key): mixed
    {
        $config = self::load();
        if (!array_key_exists($key, $config)) {
            throw new \InvalidArgumentException('Unknown auth config key: ' . $key);
        }
        return $config[$key];
    }

    public static function connection(): Connection
    {
        self::load();
        return self::$connection ?? Database::connection();
    }

    /** Raw key bytes: the base64url-decoded secret when it decodes strictly to 32+ bytes, else the raw string. */
    public static function secret(): string
    {
        $configured = self::load()['secret'];
        $decoded = Jwt::base64UrlDecode($configured);
        $secret = $decoded !== null && strlen($decoded) >= 32 ? $decoded : $configured;
        if (strlen($secret) < 32) {
            throw new \RuntimeException('Auth secret must be at least 32 bytes.');
        }
        return $secret;
    }

    public static function now(): int
    {
        if (self::$clock === null) {
            return time();
        }
        $now = (self::$clock)();
        if (!is_int($now)) {
            throw new \RuntimeException('Auth clock must return an int.');
        }
        return $now;
    }

    public static function useClock(?\Closure $clock): void
    {
        self::$clock = $clock;
    }

    /** @return array{access_token: string, token_type: 'Bearer', expires_in: int} */
    public static function issueAccessToken(int $userId): array
    {
        if ($userId < 1) {
            throw new \InvalidArgumentException('User id must be a positive integer.');
        }
        $ttl = self::config('access_ttl');
        $now = self::now();
        $token = Jwt::encode([
            'iss' => self::config('issuer'),
            'sub' => (string) $userId,
            'iat' => $now,
            'exp' => $now + $ttl,
            'jti' => bin2hex(random_bytes(16)),
            'typ' => 'access',
        ], self::secret());
        return ['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => $ttl];
    }

    /** Returns the verified claims, or throws the generic 401. A bad secret stays a 500. */
    public static function verifyAccessToken(#[\SensitiveParameter] string $token): array
    {
        $secret = self::secret();
        try {
            $claims = Jwt::decode($token, $secret);
        } catch (InvalidTokenException) {
            throw self::unauthenticated();
        }
        $now = self::now();
        $leeway = self::config('leeway');
        if (($claims['typ'] ?? null) !== 'access'
            || ($claims['iss'] ?? null) !== self::config('issuer')
            || !is_int($claims['exp'] ?? null) || !($now - $leeway < $claims['exp'])
            || !is_int($claims['iat'] ?? null) || !($claims['iat'] <= $now + $leeway)
            || self::userIdFrom($claims['sub'] ?? null) === null) {
            throw self::unauthenticated();
        }
        return $claims;
    }

    public static function authenticate(Request $request): Request
    {
        $header = $request->header('Authorization');
        if (!is_string($header) || preg_match('/^Bearer ([A-Za-z0-9_.-]{1,4096})$/Di', $header, $match) !== 1) {
            throw self::unauthenticated();
        }
        return $request->withAttribute('auth.claims', self::verifyAccessToken($match[1]));
    }

    public static function id(Request $request): ?int
    {
        $claims = $request->attribute('auth.claims');
        return is_array($claims) ? self::userIdFrom($claims['sub'] ?? null) : null;
    }

    /** The authenticated user's row without password_hash, loaded at most once per request; null if none or deleted. */
    public static function user(Request $request): ?array
    {
        $id = self::id($request);
        if ($id === null) {
            return null;
        }
        self::$users ??= new \WeakMap();
        if (!isset(self::$users[$request])) {
            self::$users[$request] = ['user' => (new Users(self::connection()))->find($id)];
        }
        return self::$users[$request]['user'];
    }

    public static function unauthenticated(): HttpException
    {
        return new HttpException(401, 'Unauthenticated', ['WWW-Authenticate' => 'Bearer']);
    }

    private static function userIdFrom(mixed $sub): ?int
    {
        if (!is_string($sub) || preg_match('/^[1-9][0-9]{0,18}$/D', $sub) !== 1) {
            return null;
        }
        $id = filter_var($sub, FILTER_VALIDATE_INT);
        return is_int($id) ? $id : null;
    }

    private static function load(): array
    {
        if (self::$config === null) {
            $root = require dirname(__DIR__, 2) . '/config.php';
            self::$config = self::validate(array_replace(self::DEFAULTS, $root['auth'] ?? []));
            self::$debug = ($root['debug'] ?? false) === true;
        }
        return self::$config;
    }

    private static function validate(#[\SensitiveParameter] array $config): array
    {
        if (!is_bool($config['enabled']) || !is_string($config['secret'])
            || !is_string($config['issuer']) || $config['issuer'] === '') {
            throw new \InvalidArgumentException('Auth config: enabled must be bool, secret a string, issuer a non-empty string.');
        }
        foreach (['access_ttl', 'refresh_ttl', 'login_max_attempts', 'login_max_attempts_per_ip', 'login_window'] as $key) {
            if (!is_int($config[$key]) || $config[$key] < 1) {
                throw new \InvalidArgumentException('Auth config ' . $key . ' must be a positive integer.');
            }
        }
        if (!is_int($config['leeway']) || $config['leeway'] < 0 || $config['leeway'] > 300) {
            throw new \InvalidArgumentException('Auth config leeway must be an integer from 0 to 300.');
        }
        return $config;
    }
}

<?php
declare(strict_types=1);

namespace App\Http;

use RouteJet\Auth\Auth;
use RouteJet\Auth\LoginThrottle;
use RouteJet\Auth\PasswordHasher;
use RouteJet\Auth\RefreshTokens;
use RouteJet\Auth\Users;
use RouteJet\Http\HttpException;
use RouteJet\Http\Request;
use RouteJet\Http\Response;

/** The /auth/* endpoints. Lives in app/ so projects can change the responses. */
final class AuthController
{
    private const NO_STORE = ['Cache-Control' => 'no-store'];

    public function register(Request $request): Response
    {
        self::ensureEnabled();
        $input = self::validate($request, ['name', 'email', 'password']);
        if ($input instanceof Response) {
            return $input;
        }
        // Hashing is expensive: only after every field has passed validation.
        $hash = PasswordHasher::hash($input['password']);
        $connection = Auth::connection();
        $users = new Users($connection);
        try {
            $result = $connection->transaction(function () use ($users, $input, $hash): ?array {
                if ($users->findByEmail($input['email']) !== null) {
                    return null;
                }
                $id = $users->create($input['name'], $input['email'], $hash);
                $user = $users->find($id) ?? throw new \RuntimeException('Registered user not found.');
                return $this->tokens($id, $user);
            });
        } catch (\PDOException $exception) {
            // A concurrent registration won the unique index on email.
            if ($users->findByEmail($input['email']) === null) {
                throw $exception;
            }
            $result = null;
        }
        if ($result === null) {
            return Response::json(['error' => 'Email already registered'], 409, self::NO_STORE);
        }
        return Response::json($result, 201, self::NO_STORE);
    }

    public function login(Request $request): Response
    {
        self::ensureEnabled();
        $input = self::validate($request, ['email', 'password']);
        if ($input instanceof Response) {
            return $input;
        }
        $connection = Auth::connection();
        $throttle = new LoginThrottle($connection);
        $ip = $request->ip();
        $retryAfter = $throttle->retryAfter($input['email'], $ip);
        if ($retryAfter !== null) {
            return Response::json(['error' => 'Too many login attempts'], 429,
                ['Retry-After' => (string) $retryAfter] + self::NO_STORE);
        }
        $users = new Users($connection);
        $user = $users->findByEmail($input['email']);
        $hash = $user['password_hash'] ?? null;
        // verify() runs the dummy hash when the user or hash is missing, so timing matches.
        if (!PasswordHasher::verify($input['password'], is_string($hash) ? $hash : null) || $user === null) {
            $throttle->fail($input['email'], $ip);
            return Response::json(['error' => 'Invalid credentials'], 401, self::NO_STORE);
        }
        // Fail on a bad secret before the counters are cleared or the hash is rewritten: no reset, no password oracle.
        Auth::secret();
        $throttle->clear($input['email'], $ip);
        $id = (int) $user['id'];
        if (PasswordHasher::needsRehash($hash)) {
            $users->setPasswordHash($id, PasswordHasher::hash($input['password']));
        }
        return Response::json($this->tokens($id, $users->public($user)), 200, self::NO_STORE);
    }

    public function refresh(Request $request): Response
    {
        self::ensureEnabled();
        $input = self::validate($request, ['refresh_token']);
        if ($input instanceof Response) {
            return $input;
        }
        // Fail on a bad secret before the presented token is consumed.
        Auth::secret();
        $connection = Auth::connection();
        // rotate() must run outside any transaction so a reuse revocation is never rolled back.
        $rotated = (new RefreshTokens($connection))->rotate($input['refresh_token']);
        $user = (new Users($connection))->find($rotated['user_id']) ?? throw Auth::unauthenticated();
        return Response::json(
            self::payload($user, Auth::issueAccessToken($rotated['user_id']), $rotated['refresh_token']),
            200,
            self::NO_STORE,
        );
    }

    public function logout(Request $request): Response
    {
        self::ensureEnabled();
        $input = self::validate($request, ['refresh_token']);
        if ($input instanceof Response) {
            return $input;
        }
        (new RefreshTokens(Auth::connection()))->revoke($input['refresh_token']);
        return new Response('', 204, self::NO_STORE);
    }

    public function logoutAll(Request $request): Response
    {
        self::ensureEnabled();
        $request = Auth::authenticate($request);
        $id = Auth::id($request) ?? throw Auth::unauthenticated();
        (new RefreshTokens(Auth::connection()))->revokeAll($id);
        return new Response('', 204, self::NO_STORE);
    }

    public function me(Request $request): Response
    {
        self::ensureEnabled();
        $request = Auth::authenticate($request);
        $user = Auth::user($request) ?? throw Auth::unauthenticated();
        return Response::json(['user' => $user], 200, self::NO_STORE);
    }

    /** Issues a new access token and refresh token for the user. */
    private function tokens(int $userId, array $user): array
    {
        // Access token first: a bad secret fails before a refresh token is stored.
        $access = Auth::issueAccessToken($userId);
        return self::payload($user, $access, (new RefreshTokens(Auth::connection()))->issue($userId));
    }

    private static function payload(array $user, array $access, string $refreshToken): array
    {
        return [
            'user' => $user,
            'access_token' => $access['access_token'],
            'token_type' => 'Bearer',
            'expires_in' => $access['expires_in'],
            'refresh_token' => $refreshToken,
        ];
    }

    /** Auth disabled: the routes do not exist. */
    private static function ensureEnabled(): void
    {
        if (!Auth::enabled()) {
            throw new HttpException(404, 'Not Found');
        }
    }

    /**
     * Returns the normalized fields, or a 422 response.
     *
     * @param list<string> $fields
     */
    private static function validate(Request $request, array $fields): array|Response
    {
        $body = $request->json();
        if (!is_array($body) || array_is_list($body)) {
            return self::invalid(['body' => 'Expected a JSON object.']);
        }
        $values = [];
        $errors = [];
        foreach ($fields as $field) {
            $value = $body[$field] ?? null;
            [$normalized, $error] = match ($field) {
                'email' => self::email($value),
                'name' => self::name($value),
                'password' => [$value, PasswordHasher::validate($value)],
                'refresh_token' => is_string($value) && $value !== '' && strlen($value) <= 128
                    ? [$value, null] : [null, 'Refresh token must be a string of 1 to 128 bytes.'],
            };
            if ($error !== null) {
                $errors[$field] = $error;
            } else {
                $values[$field] = $normalized;
            }
        }
        return $errors === [] ? $values : self::invalid($errors);
    }

    private static function email(mixed $value): array
    {
        $error = 'Email must be a valid address of at most 255 bytes.';
        if (!is_string($value)) {
            return [null, $error];
        }
        $email = strtolower(trim($value));
        if ($email === '' || strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return [null, $error];
        }
        return [$email, null];
    }

    private static function name(mixed $value): array
    {
        $error = 'Name must be 1 to 255 bytes of valid UTF-8.';
        if (!is_string($value)) {
            return [null, $error];
        }
        $name = trim($value);
        if ($name === '' || strlen($name) > 255 || preg_match('//u', $name) !== 1) {
            return [null, $error];
        }
        return [$name, null];
    }

    private static function invalid(array $fields): Response
    {
        return Response::json(['error' => 'Validation failed', 'fields' => $fields], 422, self::NO_STORE);
    }
}

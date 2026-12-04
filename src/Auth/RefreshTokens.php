<?php
declare(strict_types=1);

namespace RouteJet\Auth;

use RouteJet\Database\Connection;

/**
 * Opaque rotating refresh tokens. Only sha256 of a token is stored; the raw value is returned to the client once.
 * Reusing a rotated token revokes every token of that user.
 */
class RefreshTokens
{
    public function __construct(private readonly Connection $connection) {}

    /** Returns the raw token: 32 random bytes, base64url without padding. */
    public function issue(int $userId): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = Auth::now();
        $this->connection->table('refresh_tokens')->insert([
            'user_id' => $userId,
            'token_hash' => self::hash($token),
            'expires_at' => $now + Auth::config('refresh_ttl'),
            'revoked_at' => null,
            'created_at' => $now,
        ]);
        return $token;
    }

    /**
     * Revokes the given token and issues a new one, or throws the generic 401.
     * Must not run inside a caller's transaction: a reuse revocation is committed before the 401 is thrown.
     *
     * @return array{user_id: int, refresh_token: string}
     */
    public function rotate(#[\SensitiveParameter] string $token): array
    {
        if ($this->connection->pdo()->inTransaction()) {
            throw new \LogicException('Refresh token rotation must not run inside a transaction.');
        }
        $now = Auth::now();
        $row = $this->connection->table('refresh_tokens')->where('token_hash', self::hash($token))->first();
        if ($row === null || (int) $row['expires_at'] <= $now) {
            throw Auth::unauthenticated();
        }
        $userId = (int) $row['user_id'];
        if ($row['revoked_at'] !== null) {
            $this->revokeAll($userId);
            throw Auth::unauthenticated();
        }
        if ((new Users($this->connection))->find($userId) === null) {
            $this->connection->table('refresh_tokens')->where('user_id', $userId)->delete();
            throw Auth::unauthenticated();
        }
        $new = $this->connection->transaction(function () use ($row, $userId, $now): ?string {
            if (!$this->markRotated((int) $row['id'])) {
                return null; // Lost a race: another request already rotated this token.
            }
            $this->connection->table('refresh_tokens')->where('user_id', $userId)->where('expires_at', '<=', $now)->delete();
            return $this->issue($userId);
        });
        if ($new === null) {
            $this->revokeAll($userId);
            throw Auth::unauthenticated();
        }
        return ['user_id' => $userId, 'refresh_token' => $new];
    }

    /** Revokes one token; unknown or already revoked tokens are ignored. */
    public function revoke(#[\SensitiveParameter] string $token): void
    {
        $this->connection->table('refresh_tokens')->where('token_hash', self::hash($token))
            ->where('revoked_at', null)->update(['revoked_at' => Auth::now()]);
    }

    public function revokeAll(int $userId): void
    {
        $this->connection->table('refresh_tokens')->where('user_id', $userId)
            ->where('revoked_at', null)->update(['revoked_at' => Auth::now()]);
    }

    /**
     * @internal Conditional update; true only when this call changed exactly one row.
     */
    public function markRotated(int $id): bool
    {
        return $this->connection->table('refresh_tokens')->where('id', $id)
            ->where('revoked_at', null)->update(['revoked_at' => Auth::now()]) === 1;
    }

    private static function hash(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }
}

<?php
declare(strict_types=1);

namespace RouteJet\Auth;

use RouteJet\Database\Connection;

/** Reads and writes users through the table, never the model, because the model hides password_hash. */
final class Users
{
    public function __construct(private readonly Connection $connection) {}

    /** Includes password_hash. Emails are compared lowercased. */
    public function findByEmail(string $email): ?array
    {
        return $this->connection->table('users')->where('email', strtolower($email))->first();
    }

    public function find(int $id): ?array
    {
        $row = $this->connection->table('users')->where('id', $id)->first();
        return $row === null ? null : $this->public($row);
    }

    public function create(string $name, string $email, #[\SensitiveParameter] string $passwordHash): int
    {
        $now = gmdate('Y-m-d H:i:s', Auth::now());
        return (int) $this->connection->table('users')->insert([
            'name' => $name,
            'email' => strtolower($email),
            'password_hash' => $passwordHash,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function setPasswordHash(int $id, #[\SensitiveParameter] string $hash): void
    {
        $this->connection->table('users')->where('id', $id)->update([
            'password_hash' => $hash,
            'updated_at' => gmdate('Y-m-d H:i:s', Auth::now()),
        ]);
    }

    /** Sets a new hash and revokes every refresh token of the user; issued access tokens stay valid until they expire. */
    public function resetPassword(int $id, #[\SensitiveParameter] string $hash, RefreshTokens $tokens): void
    {
        $this->setPasswordHash($id, $hash);
        $tokens->revokeAll($id);
    }

    public function public(array $row): array
    {
        unset($row['password_hash']);
        return $row;
    }
}

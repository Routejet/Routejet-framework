<?php
declare(strict_types=1);

namespace RouteJet\Auth;

use RouteJet\Database\Connection;

/**
 * Failed-login counters per email+IP and per IP. Keys are stored as sha256 hashes only.
 */
class LoginThrottle
{
    public function __construct(private readonly Connection $connection) {}

    /** Seconds until the oldest blocking window ends, or null when the login is allowed. */
    public function retryAfter(string $email, string $ip): ?int
    {
        $now = Auth::now();
        $window = (int) Auth::config('login_window');
        $limits = [
            self::emailKey($email, $ip) => (int) Auth::config('login_max_attempts'),
            self::ipKey($ip) => (int) Auth::config('login_max_attempts_per_ip'),
        ];
        $retry = null;
        foreach ($limits as $key => $max) {
            $row = $this->connection->table('auth_attempts')->where('key_hash', $key)->first();
            if ($row === null || (int) $row['attempts'] < $max) {
                continue;
            }
            $remaining = (int) $row['window_start'] + $window - $now;
            if ($remaining > 0) {
                $retry = max($retry ?? 0, $remaining);
            }
        }
        return $retry;
    }

    public function fail(string $email, string $ip): void
    {
        $now = Auth::now();
        $window = (int) Auth::config('login_window');
        $this->increment(self::emailKey($email, $ip), $now, $window);
        $this->increment(self::ipKey($ip), $now, $window);
        $this->connection->table('auth_attempts')->where('window_start', '<', $now - 2 * $window)->delete();
    }

    /** Resets the email+IP counter only; the per-IP counter is kept. */
    public function clear(string $email, string $ip): void
    {
        $this->connection->table('auth_attempts')->where('key_hash', self::emailKey($email, $ip))->delete();
    }

    private function increment(string $key, int $now, int $window): void
    {
        $table = fn () => $this->connection->table('auth_attempts');
        $row = $table()->where('key_hash', $key)->first();
        if ($row === null) {
            try {
                $table()->insert(['key_hash' => $key, 'attempts' => 1, 'window_start' => $now]);
                return;
            } catch (\PDOException $exception) {
                // A concurrent failure inserted the row first (unique key_hash): use the update path.
                $row = $table()->where('key_hash', $key)->first();
                if ($row === null) {
                    throw $exception;
                }
            }
        }
        if ((int) $row['window_start'] + $window <= $now) {
            // Window passed: restart. Conditional on the old window so a concurrent reset is not double-applied.
            $changed = $table()->where('key_hash', $key)->where('window_start', (int) $row['window_start'])
                ->update(['attempts' => 1, 'window_start' => $now]);
            if ($changed === 1) {
                return;
            }
        }
        $this->connection->pdo()->prepare('UPDATE auth_attempts SET attempts = attempts + 1 WHERE key_hash = ?')->execute([$key]);
    }

    private static function emailKey(string $email, string $ip): string
    {
        return hash('sha256', 'e|' . strtolower($email) . '|' . self::bucket($ip));
    }

    private static function ipKey(string $ip): string
    {
        return hash('sha256', 'i|' . self::bucket($ip));
    }

    /**
     * IPv6 keys on the /64 (one host can rotate through a whole /64); IPv4-mapped IPv6 keys as the IPv4 address;
     * IPv4 keys on the full address; anything unparsable is used as given.
     */
    private static function bucket(string $ip): string
    {
        $packed = inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return $ip;
        }
        if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }
        return inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
}

<?php
declare(strict_types=1);

namespace RouteJet\Auth;

/** Password rules and hashing: Argon2id when available, else bcrypt cost 12. */
final class PasswordHasher
{
    public const MESSAGE = 'Password must be 8 to 72 bytes of valid UTF-8.';

    /** Verified when the user has no hash, so unknown emails cost the same time as known ones. */
    public const DUMMY_HASH = '$2y$12$1ib6V/80K9Zut/539Vw7iuafVfsIds0AU9gtjm4AbvsUHfnr5josq';

    /** Same purpose as DUMMY_HASH, with the default Argon2id cost so the timing matches real hashes. */
    private const DUMMY_ARGON2ID_HASH = '$argon2id$v=19$m=65536,t=4,p=1$MEN6V1hZLzZCQ0RQZWNZaA$0Adj3e9uyrMbd6uUGNtAyak11ld/ctaH+p/wlUeMXsE';

    /** Returns an error message, or null when the password is acceptable. NUL bytes are refused: bcrypt throws on them. */
    public static function validate(#[\SensitiveParameter] mixed $password): ?string
    {
        if (!is_string($password) || strlen($password) < 8 || strlen($password) > 72
            || str_contains($password, "\0") || preg_match('//u', $password) !== 1) {
            return self::MESSAGE;
        }
        return null;
    }

    public static function hash(#[\SensitiveParameter] string $password): string
    {
        return password_hash($password, self::algorithm(), self::options());
    }

    public static function verify(#[\SensitiveParameter] string $password, #[\SensitiveParameter] ?string $hash): bool
    {
        if ($hash === null) {
            password_verify($password, self::algorithm() === PASSWORD_BCRYPT ? self::DUMMY_HASH : self::DUMMY_ARGON2ID_HASH);
            return false;
        }
        return password_verify($password, $hash);
    }

    public static function needsRehash(#[\SensitiveParameter] string $hash): bool
    {
        return password_needs_rehash($hash, self::algorithm(), self::options());
    }

    private static function algorithm(): string
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    private static function options(): array
    {
        return self::algorithm() === PASSWORD_BCRYPT ? ['cost' => 12] : [];
    }
}

<?php
declare(strict_types=1);

namespace RouteJet\Auth;

/** Minimal HS256-only JWT. The header is fixed; nothing in it (kid, jku, x5u...) is honoured. */
final class Jwt
{
    public const MAX_LENGTH = 4096;
    private const HEADER = ['alg' => 'HS256', 'typ' => 'JWT'];

    public static function encode(array $claims, #[\SensitiveParameter] string $secret): string
    {
        self::assertSecret($secret);
        if ($claims === [] || array_is_list($claims)) {
            throw new \InvalidArgumentException('JWT claims must be a non-empty object.');
        }
        $signingInput = self::base64UrlEncode(json_encode(self::HEADER, JSON_THROW_ON_ERROR))
            . '.' . self::base64UrlEncode(json_encode($claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        return $signingInput . '.' . self::base64UrlEncode(hash_hmac('sha256', $signingInput, $secret, true));
    }

    /** Checks structure, header and signature only; the caller validates the claims. */
    public static function decode(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $secret): array
    {
        self::assertSecret($secret);
        if (strlen($token) > self::MAX_LENGTH) {
            throw new InvalidTokenException('Token too long.');
        }
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new InvalidTokenException('Token must have three parts.');
        }
        $decoded = [];
        foreach ($parts as $part) {
            $bytes = self::base64UrlDecode($part);
            if ($bytes === null || $bytes === '') {
                throw new InvalidTokenException('Token part is not strict base64url.');
            }
            $decoded[] = $bytes;
        }
        // Authenticate the bytes before interpreting any of them.
        $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], $secret, true);
        if (!hash_equals($expected, $decoded[2])) {
            throw new InvalidTokenException('Token signature mismatch.');
        }
        try {
            $header = json_decode($decoded[0], true, 4, JSON_THROW_ON_ERROR);
            $claims = json_decode($decoded[1], true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidTokenException('Token JSON is invalid.');
        }
        if (!is_array($header)) {
            throw new InvalidTokenException('Token header is invalid.');
        }
        ksort($header);
        if ($header !== self::HEADER) {
            throw new InvalidTokenException('Token header is invalid.');
        }
        if (!is_array($claims) || $claims === [] || array_is_list($claims)) {
            throw new InvalidTokenException('Token payload is not an object.');
        }
        return $claims;
    }

    public static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /** Strict: base64url alphabet only, no padding, canonical encoding. Returns null when invalid. */
    public static function base64UrlDecode(string $data): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/D', $data) !== 1 || strlen($data) % 4 === 1) {
            return null;
        }
        $bytes = base64_decode(strtr($data, '-_', '+/'), true);
        // Reject non-canonical forms (unused trailing bits set) so each value has one encoding.
        if ($bytes === false || self::base64UrlEncode($bytes) !== $data) {
            return null;
        }
        return $bytes;
    }

    private static function assertSecret(#[\SensitiveParameter] string $secret): void
    {
        if (strlen($secret) < 32) {
            throw new \InvalidArgumentException('JWT secret must be at least 32 bytes.');
        }
    }
}

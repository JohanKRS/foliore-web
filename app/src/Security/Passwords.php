<?php

declare(strict_types=1);

namespace Foliore\Security;

final class Passwords
{
    public const MIN_LENGTH = 8;
    public const MAX_LENGTH = 256;

    public static function hash(string $password): string
    {
        return password_hash($password, self::algorithm());
    }

    public static function verify(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, self::algorithm());
    }

    /** @return string|null an error code, or null when the password is acceptable */
    public static function problem(string $password): ?string
    {
        $length = mb_strlen($password);
        if ($length < self::MIN_LENGTH) {
            return 'password_too_short';
        }
        if ($length > self::MAX_LENGTH) {
            return 'password_too_long';
        }
        return null;
    }

    private static function algorithm(): string|int|null
    {
        // Argon2id where PHP was built with it; bcrypt otherwise.
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }
}

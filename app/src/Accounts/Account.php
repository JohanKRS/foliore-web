<?php

declare(strict_types=1);

namespace Foliore\Accounts;

/** One row of the users table: who signs in, with which role, and where their library is. */
final class Account
{
    public const ADMIN = 'admin';
    public const MEMBER = 'member';
    public const ROLES = [self::ADMIN, self::MEMBER];

    /** The person chose this password. */
    public const PASSWORD_SET = 'set';
    /** An administrator chose it for a new account; the person picks their own at the first sign-in. */
    public const PASSWORD_NEW = 'new';
    /** An administrator replaced a forgotten password; the library needs the recovery key or starts over. */
    public const PASSWORD_RESET = 'reset';

    public function __construct(
        public readonly string $id,
        public readonly string $username,
        public readonly string $role,
        /** '' for the library kept in the main database, otherwise users/<id> inside the data folder. */
        public readonly string $libraryDir,
        public readonly string $passwordHash,
        public readonly string $passwordState,
        public readonly int $createdAt,
        public readonly ?int $lastSignInAt,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (string) $row['id'],
            (string) $row['username'],
            in_array($row['role'], self::ROLES, true) ? (string) $row['role'] : self::MEMBER,
            (string) $row['library_dir'],
            (string) $row['password_hash'],
            (string) $row['password_state'],
            (int) $row['created_at'],
            $row['last_sign_in_at'] === null ? null : (int) $row['last_sign_in_at'],
        );
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ADMIN;
    }

    /** The first account's library lives in the main database, next to the accounts themselves. */
    public function ownsMainLibrary(): bool
    {
        return $this->libraryDir === '';
    }

    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'username' => $this->username, 'role' => $this->role, 'libraryDir' => $this->libraryDir];
    }
}

<?php

declare(strict_types=1);

namespace Foliore\Accounts;

use Foliore\Http\HttpError;
use PDO;

/** The users table of the main database. */
final class Accounts
{
    public const USERNAME_MAX = 64;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Trims the name; letters, digits and . _ - @ only, so it reads the same everywhere. */
    public static function normalizeUsername(string $username): string
    {
        $username = trim($username);
        if (class_exists(\Normalizer::class)) {
            $username = (string) \Normalizer::normalize($username, \Normalizer::FORM_C);
        }
        return $username;
    }

    /** @return string|null an error code, or null when the name can be used */
    public static function usernameProblem(string $username): ?string
    {
        if ($username === '') {
            return 'username_required';
        }
        if (mb_strlen($username) > self::USERNAME_MAX) {
            return 'username_too_long';
        }
        if (preg_match('/^[\p{L}\p{N}][\p{L}\p{N}._@-]*$/u', $username) !== 1) {
            return 'username_invalid';
        }
        return null;
    }

    public function count(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    }

    public function adminCount(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
    }

    public function find(?string $id): ?Account
    {
        if ($id === null || $id === '') {
            return null;
        }
        $statement = $this->pdo->prepare('SELECT * FROM users WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();
        return $row === false ? null : Account::fromRow($row);
    }

    /** Names match without regard to case (the column is COLLATE NOCASE for ASCII; Unicode is folded here). */
    public function findByUsername(string $username): ?Account
    {
        $username = self::normalizeUsername($username);
        if ($username === '') {
            return null;
        }
        $statement = $this->pdo->prepare('SELECT * FROM users WHERE username = ?');
        $statement->execute([$username]);
        $row = $statement->fetch();
        if ($row !== false) {
            return Account::fromRow($row);
        }
        $folded = mb_strtolower($username);
        foreach ($this->all() as $account) {
            if (mb_strtolower($account->username) === $folded) {
                return $account;
            }
        }
        return null;
    }

    /** The only account, when there is exactly one: its sign-in needs no name. */
    public function only(): ?Account
    {
        $rows = $this->pdo->query('SELECT * FROM users LIMIT 2')->fetchAll();
        return count($rows) === 1 ? Account::fromRow($rows[0]) : null;
    }

    public function owner(): ?Account
    {
        $row = $this->pdo->query("SELECT * FROM users WHERE library_dir = ''")->fetch();
        return $row === false ? null : Account::fromRow($row);
    }

    /** @return list<Account> sorted by name */
    public function all(): array
    {
        $rows = $this->pdo->query('SELECT * FROM users ORDER BY username COLLATE NOCASE')->fetchAll();
        return array_map(static fn (array $row): Account => Account::fromRow($row), $rows);
    }

    public function insert(string $id, string $username, string $role, string $libraryDir, string $passwordHash, string $passwordState, int $now): Account
    {
        $this->assertUsernameFree($username, null);
        $this->pdo->prepare('INSERT INTO users (id, username, role, library_dir, password_hash, password_state, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$id, $username, $role, $libraryDir, $passwordHash, $passwordState, $now]);
        return $this->find($id) ?? throw new \LogicException('The new account was not saved');
    }

    public function setPassword(string $id, string $passwordHash, string $state): void
    {
        $this->pdo->prepare('UPDATE users SET password_hash = ?, password_state = ? WHERE id = ?')->execute([$passwordHash, $state, $id]);
    }

    public function setRole(string $id, string $role): void
    {
        $this->pdo->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$role, $id]);
    }

    public function rename(string $id, string $username): void
    {
        $this->assertUsernameFree($username, $id);
        $this->pdo->prepare('UPDATE users SET username = ? WHERE id = ?')->execute([$username, $id]);
    }

    public function setLibraryDir(string $id, string $libraryDir): void
    {
        $this->pdo->prepare('UPDATE users SET library_dir = ? WHERE id = ?')->execute([$libraryDir, $id]);
    }

    public function touchSignIn(string $id, int $now): void
    {
        $this->pdo->prepare('UPDATE users SET last_sign_in_at = ? WHERE id = ?')->execute([$now, $id]);
    }

    public function delete(string $id): void
    {
        $this->pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
    }

    private function assertUsernameFree(string $username, ?string $exceptId): void
    {
        $existing = $this->findByUsername($username);
        if ($existing !== null && $existing->id !== $exceptId) {
            throw new HttpError(409, 'username_taken', 'Another account already uses this name.');
        }
    }
}

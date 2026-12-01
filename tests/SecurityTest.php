<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Security\LoginThrottle;
use Foliore\Security\Passwords;
use Foliore\Security\SecretBox;
use Foliore\Security\Sessions;
use Foliore\Storage\Database;
use Foliore\Storage\Migrator;
use PDO;

final class SecurityTest extends TestCase
{
    private function database(): PDO
    {
        $pdo = Database::open($this->temporaryDir() . '/test.sqlite');
        (new Migrator($pdo, dirname(__DIR__) . '/app/migrations'))->migrate();
        foreach (['u1' => 'ana', 'u2' => 'bia'] as $id => $name) {
            $pdo->prepare("INSERT INTO users (id, username, role, library_dir, password_hash, password_state, created_at) VALUES (?, ?, 'member', '', 'x', 'set', 0)")
                ->execute([$id, $name]);
        }
        return $pdo;
    }

    public function testSecretBoxRoundTripAndWrongKey(): void
    {
        $box = new SecretBox(SecretBox::generateKey());
        $sealed = $box->seal('refresh-token');
        $this->assertTrue(str_starts_with($sealed, 'v1:'));
        $this->assertFalse(str_contains($sealed, 'refresh-token'));
        $this->assertSame('refresh-token', $box->open($sealed));
        $this->assertTrue($box->seal('refresh-token') !== $sealed, 'each seal uses a new nonce');
        $other = new SecretBox(SecretBox::generateKey());
        $this->assertThrows(\RuntimeException::class, static fn () => $other->open($sealed));
    }

    public function testPasswordRules(): void
    {
        $this->assertSame('password_too_short', Passwords::problem('1234567'));
        $this->assertSame(null, Passwords::problem('12345678'));
        $this->assertSame(null, Passwords::problem('ãéîõü-çã'), 'length counts characters, not bytes');
        $this->assertSame('password_too_long', Passwords::problem(str_repeat('a', 257)));
        $hash = Passwords::hash('correct horse');
        $this->assertTrue(Passwords::verify('correct horse', $hash));
        $this->assertFalse(Passwords::verify('correct horse ', $hash));
    }

    public function testSessionsStoreOnlyTheTokenHash(): void
    {
        $pdo = $this->database();
        $sessions = new Sessions($pdo);
        $created = $sessions->create('u1', '203.0.113.7', 'Test', 1000);
        $stored = $pdo->query('SELECT id_hash FROM sessions')->fetchColumn();
        $this->assertSame(hash('sha256', $created['token']), $stored);
        $found = $sessions->find($created['token'], 1001);
        $this->assertSame($created['csrf'], $found['csrf']);
        $this->assertSame('u1', $found['userId']);
        $this->assertSame(null, $sessions->find('not-a-token', 1001));
        $this->assertSame(null, $sessions->find(str_repeat('a', 64), 1001));
    }

    public function testSessionsSlideAndExpire(): void
    {
        $sessions = new Sessions($this->database());
        $created = $sessions->create('u1', '203.0.113.7', 'Test', 0);
        // Used after 29 days: still valid, and the expiry moves forward.
        $this->assertTrue($sessions->find($created['token'], 29 * 86400) !== null);
        $this->assertTrue($sessions->find($created['token'], 58 * 86400) !== null);
        // Then left alone for more than 30 days.
        $this->assertSame(null, $sessions->find($created['token'], 89 * 86400));
    }

    public function testDestroyOthersKeepsCurrentSession(): void
    {
        $sessions = new Sessions($this->database());
        $mine = $sessions->create('u1', '203.0.113.7', 'A', 10);
        $sessions->create('u1', '203.0.113.8', 'B', 10);
        $sessions->create('u1', '203.0.113.9', 'C', 10);
        $someoneElse = $sessions->create('u2', '203.0.113.9', 'D', 10);
        $this->assertSame(2, $sessions->destroyOthers($mine['idHash'], 'u1'));
        $this->assertSame(1, $sessions->count('u1', 11));
        $this->assertTrue($sessions->find($mine['token'], 11) !== null);
        $this->assertTrue($sessions->find($someoneElse['token'], 11) !== null, 'another account keeps its browsers');
        $this->assertSame(1, $sessions->destroyForUser('u2'));
        $this->assertSame(null, $sessions->find($someoneElse['token'], 11));
    }

    public function testThrottleAllowsFewFailuresThenDoublesTheWait(): void
    {
        $throttle = new LoginThrottle($this->database());
        $ip = '198.51.100.1';
        $now = 10_000;
        for ($i = 0; $i < LoginThrottle::FREE_FAILURES - 1; $i++) {
            $throttle->record($ip, false, $now);
            $this->assertSame(0, $throttle->retryAfter($ip, $now));
        }
        $throttle->record($ip, false, $now);
        $this->assertSame(30, $throttle->retryAfter($ip, $now));
        $throttle->record($ip, false, $now + 30);
        $this->assertSame(60, $throttle->retryAfter($ip, $now + 30));
        $this->assertSame(0, $throttle->retryAfter('198.51.100.2', $now + 30), 'other addresses are not affected');
        // A success clears the count for that address.
        $throttle->record($ip, true, $now + 100);
        $this->assertSame(0, $throttle->retryAfter($ip, $now + 100));
    }

    public function testThrottleWaitIsCapped(): void
    {
        $throttle = new LoginThrottle($this->database());
        for ($i = 0; $i < 40; $i++) {
            $throttle->record('198.51.100.1', false, 20_000);
        }
        $this->assertSame(LoginThrottle::MAX_DELAY, $throttle->retryAfter('198.51.100.1', 20_000));
    }
}

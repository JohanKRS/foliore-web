<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Security\LibraryKey;
use Foliore\Security\Vault;
use Foliore\Security\VaultError;
use Foliore\Storage\BlobError;
use Foliore\Storage\BlobStore;
use Foliore\Storage\Database;
use Foliore\Storage\Migrator;
use Foliore\Storage\Settings;
use PDO;

final class VaultTest extends TestCase
{
    private function database(): PDO
    {
        $pdo = Database::open($this->temporaryDir() . '/foliore.sqlite');
        (new Migrator($pdo, dirname(__DIR__) . '/app/migrations'))->migrate();
        return $pdo;
    }

    public function testPasswordAndRecoveryKeyUnlockTheSameKey(): void
    {
        $settings = new Settings($this->database());
        ['key' => $key, 'recoveryKey' => $recovery] = Vault::create($settings, 'a long password');
        $this->assertTrue(preg_match('/^[A-Z2-7]{4}(-[A-Z2-7]{4}){7}$/', $recovery) === 1, $recovery);
        $this->assertSame($key->secretKey(), Vault::unlockWithPassword($settings, 'a long password')->secretKey());
        $this->assertSame($key->secretKey(), Vault::unlockWithRecovery($settings, $recovery)->secretKey());
        // Typed by hand: lower case, spaces, a zero for the letter O.
        $typed = strtolower(str_replace(['-', 'O'], [' ', '0'], $recovery));
        $this->assertSame($key->secretKey(), Vault::unlockWithRecovery($settings, $typed)->secretKey());
        $this->assertThrows(VaultError::class, static fn () => Vault::unlockWithPassword($settings, 'another password'), 'wrong_password');
        $this->assertThrows(VaultError::class, static fn () => Vault::unlockWithRecovery($settings, 'AAAA-AAAA'), 'wrong_recovery_key');
    }

    public function testSecretsAreNotStoredInTheClear(): void
    {
        $pdo = $this->database();
        $settings = new Settings($pdo);
        ['key' => $key, 'recoveryKey' => $recovery] = Vault::create($settings, 'a long password');
        $everything = implode("\n", $pdo->query('SELECT value FROM settings')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertFalse(str_contains($everything, base64_encode($key->secretKey())));
        $this->assertFalse(str_contains($everything, $recovery));
        $this->assertFalse(str_contains($everything, bin2hex($key->secretKey())));
    }

    public function testNewPasswordAndNewRecoveryKeyReplaceTheOldOnes(): void
    {
        $settings = new Settings($this->database());
        ['key' => $key, 'recoveryKey' => $old] = Vault::create($settings, 'first password');
        Vault::setPassword($settings, $key, 'second password');
        $this->assertThrows(VaultError::class, static fn () => Vault::unlockWithPassword($settings, 'first password'), 'wrong_password');
        $this->assertSame($key->secretKey(), Vault::unlockWithPassword($settings, 'second password')->secretKey());
        $new = Vault::newRecoveryKey($settings, $key);
        $this->assertTrue($new !== $old);
        $this->assertThrows(VaultError::class, static fn () => Vault::unlockWithRecovery($settings, $old), 'wrong_recovery_key');
        $this->assertSame($key->secretKey(), Vault::unlockWithRecovery($settings, $new)->secretKey());
    }

    public function testSessionSealOpensOnlyWithItsToken(): void
    {
        $settings = new Settings($this->database());
        ['key' => $key] = Vault::create($settings, 'a long password');
        $token = bin2hex(random_bytes(32));
        $sealed = Vault::sealForSession($key, $token);
        $this->assertSame($key->secretKey(), Vault::openFromSession($settings, $sealed, $token)?->secretKey());
        $this->assertSame(null, Vault::openFromSession($settings, $sealed, bin2hex(random_bytes(32))));
        $this->assertSame(null, Vault::openFromSession($settings, null, $token));
        $this->assertSame(null, Vault::openFromSession($settings, 'garbage', $token));
    }

    public function testBlobsRoundTripAndRefuseTampering(): void
    {
        $pdo = $this->database();
        $dir = $this->temporaryDir();
        $blobs = new BlobStore($pdo, $dir);
        $key = LibraryKey::generate();
        foreach ([0, 1, 65535, 65536, 65537, 200_000] as $size) {
            $data = $size === 0 ? "" : random_bytes($size);
            $stored = $blobs->putString($data, $key->publicKey, 1);
            $this->assertSame(hash('sha256', $data), $stored['sha256']);
            $this->assertSame($size, $stored['size']);
            $this->assertSame($data, $blobs->readString($stored['id'], $key, 1_000_000), "size $size");
            if ($size >= 16) {
                $this->assertFalse(str_contains((string) file_get_contents("$dir/blobs/{$stored['id']}"), $data), 'stored encrypted');
            }
        }

        $data = random_bytes(150_000);
        $stored = $blobs->putString($data, $key->publicKey, 1);
        $path = "$dir/blobs/{$stored['id']}";
        $other = LibraryKey::generate();
        $this->assertThrows(BlobError::class, static fn () => $blobs->readString($stored['id'], $other, 1_000_000));

        $original = (string) file_get_contents($path);
        $tampered = $original;
        $tampered[200] = chr(ord($tampered[200]) ^ 1);
        file_put_contents($path, $tampered);
        $this->assertThrows(BlobError::class, static fn () => $blobs->readString($stored['id'], $key, 1_000_000));

        file_put_contents($path, substr($original, 0, 112 + 65553));
        $this->assertThrows(BlobError::class, static fn () => $blobs->readString($stored['id'], $key, 1_000_000), 'The file is incomplete');

        // A file moved under another blob's name does not open there.
        $second = $blobs->putString('second', $key->publicKey, 1);
        file_put_contents($path, (string) file_get_contents("$dir/blobs/{$second['id']}"));
        $this->assertThrows(BlobError::class, static fn () => $blobs->readString($stored['id'], $key, 1_000_000));
    }

    public function testUnusedBlobsAreDeletedAndUsedOnesKept(): void
    {
        $pdo = $this->database();
        $dir = $this->temporaryDir();
        $blobs = new BlobStore($pdo, $dir);
        $key = LibraryKey::generate();
        $used = $blobs->putString('used', $key->publicKey, 1)['id'];
        $unused = $blobs->putString('unused', $key->publicKey, 1)['id'];
        $pdo->exec("INSERT INTO upload (id, name, size, received, parts, state, blob_id, created_at, updated_at) VALUES ('u', 'a.epub', 1, 1, 1, 'review', '$used', 1, 1)");
        $blobs->deleteUnused([$used, $unused, null]);
        $this->assertTrue(is_file("$dir/blobs/$used"));
        $this->assertFalse(is_file("$dir/blobs/$unused"));
        $this->assertSame(null, $blobs->info($unused));
        $this->assertSame(1, $blobs->count());
    }
}

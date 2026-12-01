<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Storage\Database;
use Foliore\Storage\Migrator;
use Foliore\Storage\Settings;

/** Libraries from older versions, brought up to date. */
final class UpgradeTest extends TestCase
{
    public function testTheSyncIsDroppedAndTheLibraryKept(): void
    {
        // A library of 0.7.0 (schema 9) that synced with Google Drive.
        $old = $this->temporaryDir();
        foreach (glob(dirname(__DIR__) . '/app/migrations/*.sql') ?: [] as $file) {
            if ((int) substr(basename($file), 0, 3) <= 9) {
                copy($file, $old . '/' . basename($file));
            }
        }
        $pdo = Database::open($this->temporaryDir() . '/foliore.sqlite');
        (new Migrator($pdo, $old))->migrate();
        $this->assertSame(9, (int) $pdo->query('PRAGMA user_version')->fetchColumn());
        $settings = new Settings($pdo);
        foreach (['sync.libraryId', 'sync.google.refresh', 'settings.sync.passphrase', 'reading.channel.pushed',
            'language', 'kindle.email', 'ai.openai.apiKey', 'device_id'] as $key) {
            $settings->set($key, 'x');
        }
        $pdo->exec("INSERT INTO sync_deletion (scope, book_id) VALUES ('drive:a', 'b')");
        $pdo->exec("INSERT INTO book (id, original_file_path, original_hash_sha256, file_size_bytes, imported_at, updated_at, status, sync_status, revision, updated_by_device_id)
            VALUES ('kept', 'blob', 'hash', 1, 't', 't', 'IMPORTED', 'CONFLICT', 3, 'web')");

        (new Migrator($pdo, dirname(__DIR__) . '/app/migrations'))->migrate();

        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'sync_%'")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame([], $tables);
        $left = $pdo->query('SELECT key FROM settings ORDER BY key')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['ai.openai.apiKey', 'device_id', 'kindle.email', 'language'], $left, 'only the sync settings go');
        $book = $pdo->query("SELECT revision, sync_status FROM book WHERE id = 'kept'")->fetch();
        $this->assertSame([3, 'LOCAL_ONLY'], [(int) $book['revision'], $book['sync_status']]);
    }
}

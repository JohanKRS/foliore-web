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

    public function testTheCoversBooksHaveStartTheirHistory(): void
    {
        // A library of 0.14.0 (schema 14).
        $old = $this->temporaryDir();
        foreach (glob(dirname(__DIR__) . '/app/migrations/*.sql') ?: [] as $file) {
            if ((int) substr(basename($file), 0, 3) <= 14) {
                copy($file, $old . '/' . basename($file));
            }
        }
        $pdo = Database::open($this->temporaryDir() . '/foliore.sqlite');
        (new Migrator($pdo, $old))->migrate();
        $this->assertSame(14, (int) $pdo->query('PRAGMA user_version')->fetchColumn());
        foreach (['epub' => 'c1', 'changed' => 'c2', 'none' => null] as $id => $cover) {
            $pdo->prepare("INSERT INTO book (id, original_file_path, original_hash_sha256, file_size_bytes, imported_at, updated_at, status, sync_status, revision, updated_by_device_id,
                cover_image_path, cover_thumb_path) VALUES (?, 'blob', ?, 1, 't', '2026-12-01T10:00:00Z', 'IMPORTED', 'LOCAL_ONLY', 1, 'web', ?, ?)")
                ->execute([$id, 'hash-' . $id, $cover, $cover === null ? null : $cover . '-thumb']);
        }
        $pdo->exec('INSERT INTO book_change (book_id, line) VALUES (\'changed\', \'{"type":"cover_updated","at":"t","bookId":"changed"}\'), (\'epub\', \'{"type":"imported","at":"t","bookId":"epub"}\')');

        (new Migrator($pdo, dirname(__DIR__) . '/app/migrations'))->migrate();

        $rows = $pdo->query('SELECT book_id, source, cover_blob, thumb_blob, width, created_at FROM cover_history ORDER BY book_id')->fetchAll(\PDO::FETCH_NUM);
        $this->assertSame([
            ['changed', 'library', 'c2', 'c2-thumb', 0, '2026-12-01T10:00:00Z'],
            ['epub', 'original', 'c1', 'c1-thumb', 0, '2026-12-01T10:00:00Z'],
        ], array_map(static fn (array $row): array => [$row[0], $row[1], $row[2], $row[3], (int) $row[4], $row[5]], $rows));
    }
}

<?php

/*
 * A Foliore Web library driven from the command line, for testing the web's
 * sync against the Android app's engine on the same folder:
 *
 *   php tests/interop/web-device.php <data-dir> <remote-dir> <command> [args]
 *
 * Commands: import <epub>, sync, edit <book-id> <json-fields>, delete <book-id>,
 * prepare <book-id>, trash <book-id> [trashed-at], restore <book-id>, empty-trash,
 * books, index (the merged library index). Output is JSON. The library key is kept in <data-dir>/test-key.
 */

declare(strict_types=1);

use Foliore\Library\Books;
use Foliore\Library\Editor;
use Foliore\Library\Importer;
use Foliore\Security\LibraryKey;
use Foliore\Storage\BlobStore;
use Foliore\Storage\Database;
use Foliore\Storage\Migrator;
use Foliore\Storage\Settings;
use Foliore\Storage\TempFiles;
use Foliore\Sync\FolderStore;
use Foliore\Sync\Journal;
use Foliore\Sync\SyncDeletions;
use Foliore\Sync\SyncEngine;

require __DIR__ . '/../../app/bootstrap.php';

[, $dataDir, $remoteDir, $command] = $argv + [null, null, null, null];
if ($dataDir === null || $remoteDir === null || $command === null) {
    fwrite(STDERR, "usage: web-device.php <data-dir> <remote-dir> <command> [args]\n");
    exit(2);
}
@mkdir($dataDir, 0777, true);
$pdo = Database::open($dataDir . '/foliore.sqlite');
(new Migrator($pdo, __DIR__ . '/../../app/migrations'))->migrate();
$settings = new Settings($pdo);
$keyFile = $dataDir . '/test-key';
if (!is_file($keyFile)) {
    file_put_contents($keyFile, LibraryKey::generate()->keypair());
}
$keypair = (string) file_get_contents($keyFile);
$key = new LibraryKey(sodium_crypto_box_publickey($keypair), sodium_crypto_box_secretkey($keypair));
$deviceId = $settings->get('device_id') ?? 'web-' . bin2hex(random_bytes(8));
$settings->set('device_id', $deviceId);
$store = new FolderStore($remoteDir, 'folder:' . realpath($remoteDir));
$settings->set(SyncDeletions::SCOPE_SETTING, $store->scope());
$blobs = new BlobStore($pdo, $dataDir);
$books = new Books($pdo);
$now = time();
$editor = new Editor($pdo, $blobs, $books, new TempFiles($dataDir), $deviceId, $now);

$output = match ($command) {
    'import' => (new Importer($pdo, $blobs, $books, $deviceId, $now))->import($argv[4], basename($argv[4]), $key->publicKey, true),
    'edit' => (function () use ($books, $editor, $argv): array {
        $metadata = $books->get($argv[4])['metadata'];
        return $editor->updateMetadata($argv[4], array_replace($metadata, json_decode($argv[5], true, 8, JSON_THROW_ON_ERROR)))['metadata'];
    })(),
    'delete' => ['deleted' => $editor->delete([$argv[4]])],
    // An optional timestamp (ISO-8601) backdates the move, to test the 30 days.
    'trash' => ['trashed' => isset($argv[5]) ? (int) $books->setTrashed($argv[4], $argv[5]) : $editor->trash([$argv[4]])],
    'restore' => ['restored' => $editor->restore([$argv[4]])],
    'empty-trash' => ['deleted' => $editor->emptyTrash()],
    'prepare' => $editor->prepare($argv[4], $key)['book'],
    'sync' => (function () use ($pdo, $blobs, $books, $settings, $dataDir, $store, $key, $deviceId): array {
        $log = static function (string $message): void {
            fwrite(STDERR, "[web] $message\n");
        };
        $journal = new Journal($store, time(), $log);
        $remote = $journal->read();
        $engine = new SyncEngine($pdo, $blobs, $books, $settings, new TempFiles($dataDir), $store, $key, $deviceId, static fn (): int => time(), $log);
        $progress = $engine->begin($journal, $remote, time());
        while ($progress['state'] !== 'done') {
            $progress = $engine->step(30.0);
        }
        return $progress['result'];
    })(),
    'books' => array_map(static fn (array $b): array => [
        'id' => $b['book']['id'],
        'title' => $b['metadata']['title'],
        'publisher' => $b['metadata']['publisher'],
        'authors' => $b['metadata']['authors'],
        'revision' => $b['book']['revision'],
        'syncStatus' => $b['book']['syncStatus'],
        'status' => $b['book']['status'],
        'tags' => $b['metadata']['tags'],
        'hasCover' => $b['book']['coverImagePath'] !== null,
        'changes' => $books->changes($b['book']['id']),
        'trashedAt' => $b['book']['trashedAt'],
    ], $books->all()),
    'index' => (new Journal($store, time()))->read(),
    default => throw new InvalidArgumentException("Unknown command $command"),
};
echo $output instanceof Foliore\Sync\JsonObject ? Foliore\Sync\Json::encode($output) : json_encode($output, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";

<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Sync\Commit;
use Foliore\Sync\Journal;
use Foliore\Sync\Json;
use Foliore\Sync\JsonObject;
use Foliore\Sync\Manifest;
use Foliore\Sync\SyncDeletions;
use Foliore\Sync\Trash;

require_once __DIR__ . '/SyncDevice.php';

/** The Trash of sync format v5 (docs/trash.md) between Foliore Web installs. */
final class TrashTest extends TestCase
{
    private string $remote = '';

    private function device(string $name): SyncDevice
    {
        if ($this->remote === '') {
            $this->remote = $this->temporaryDir();
        }
        return new SyncDevice($this->temporaryDir(), $this->remote, 'web-' . $name);
    }

    /** @return list<string> */
    private function dataFolders(): array
    {
        return glob($this->remote . '/' . Journal::DATA_PREFIX . '*', GLOB_ONLYDIR) ?: [];
    }

    /** @return list<JsonObject> the journal records, oldest first */
    private function records(): array
    {
        $records = [];
        foreach (glob($this->remote . '/' . Journal::RECORD_PREFIX . '*.json') ?: [] as $path) {
            $records[] = Json::decodeObject((string) file_get_contents($path));
        }
        usort($records, static fn (JsonObject $a, JsonObject $b): int => strcmp(
            (string) $a->object('manifest')?->get('updatedAt'),
            (string) $b->object('manifest')?->get('updatedAt'),
        ));
        return $records;
    }

    private function remoteEntry(string $bookId): ?JsonObject
    {
        $journal = new Journal(new \Foliore\Sync\FolderStore($this->remote), time());
        foreach (Manifest::books($journal->read()) as $book) {
            if ($book->get('bookId') === $bookId) {
                return $book;
            }
        }
        return null;
    }

    public function testTimestamps(): void
    {
        $this->assertSame(1_800_000_000_000, Trash::millis('2027-01-15T08:00:00Z'));
        $this->assertSame(1_800_000_000_123, Trash::millis('2027-01-15T08:00:00.123456789Z'));
        $this->assertSame(1_800_000_000_500, Trash::millis('2027-01-15T08:00:00.5Z'));
        $this->assertSame(1_800_000_000_000, Trash::millis('2027-01-15T05:00:00-03:00'));
        $this->assertSame(1_800_000_000_000 - 60_000 * 8 * 60, Trash::millis('2027-01-15T00:00Z'));
        foreach (['', 'now', '2027-01-15', '2027-02-30T00:00:00Z', '2027-01-15T24:00:00Z', '2027-01-15 08:00:00Z', '2027-01-15T08:00:00z',
            '2027-01-15T08:00:00+19:00', '2027-01-15T08:00:00.1234567890Z'] as $invalid) {
            $this->assertSame(null, Trash::millis($invalid), $invalid);
        }
        // Instants first, then text; "03.5Z" is later than "03Z" although it sorts first as text.
        $this->assertSame('2027-01-15T08:00:03.5Z', Trash::latest(['2027-01-15T08:00:03Z', null, '2027-01-15T08:00:03.5Z']));
        $this->assertSame('2027-01-15T08:00:03Z', Trash::latest(['2027-01-15T08:00:03.000Z', '2027-01-15T08:00:03Z']), 'same instant: the larger text');
        $this->assertSame('2020-01-01T00:00:00Z', Trash::latest(['not a time', '2020-01-01T00:00:00Z']));
        $this->assertSame(null, Trash::latest([null, 5, false]));
        $this->assertFalse(Trash::expired('not a time', 1_800_000_000), 'an unreadable time never deletes a book');
        $this->assertTrue(Trash::expired('2027-01-15T08:00:00Z', 1_800_000_000 + Trash::RETENTION_SECONDS));
        $this->assertFalse(Trash::expired('2027-01-15T08:00:00Z', 1_800_000_000 + Trash::RETENTION_SECONDS - 1));
    }

    public function testThreeWayDecision(): void
    {
        $t1 = '2027-01-15T08:00:00Z';
        $t2 = '2027-01-16T08:00:00Z';
        $this->assertSame($t1, Trash::resolve(true, null, null, $t1), 'trashed elsewhere');
        $this->assertSame($t1, Trash::resolve(true, null, $t1, null), 'trashed here');
        $this->assertSame(null, Trash::resolve(true, $t1, null, $t1), 'restored here');
        $this->assertSame(null, Trash::resolve(true, $t1, $t1, null), 'restored elsewhere');
        $this->assertSame($t2, Trash::resolve(true, null, $t1, $t2), 'trashed on both: the later time');
        $this->assertSame($t1, Trash::resolve(true, $t2, null, $t1), 'restored here, trashed again elsewhere: the Trash wins');
        $this->assertSame($t1, Trash::resolve(false, null, null, $t1), 'no base: the Trash wins');
        $this->assertSame($t1, Trash::resolve(false, null, $t1, null));
    }

    public function testMovingToTheTrashTravelsWithoutTransfersAndRestoreToo(): void
    {
        $a = $this->device('a');
        $b = $this->device('b');
        $id = $a->import($this->makeEpub(['title' => 'Senhora']));
        $a->sync();
        $b->sync();
        $folders = $this->dataFolders();
        $before = $a->books->get($id)['book'];

        $a->trash($id);
        $after = $a->books->get($id)['book'];
        $this->assertSame(['revision' => $before['revision'], 'updatedAt' => $before['updatedAt'], 'syncStatus' => 'SYNCED'],
            ['revision' => $after['revision'], 'updatedAt' => $after['updatedAt'], 'syncStatus' => $after['syncStatus']]);
        $this->assertSame([], array_map(static fn (array $b): string => $b['book']['id'], $a->books->shelf(true)));
        $this->assertSame(['uploaded' => 0, 'downloaded' => 0, 'conflicted' => 0], $a->sync());
        $this->assertSame($folders, $this->dataFolders(), 'no file moves for the Trash');
        $this->assertSame($after['trashedAt'], Trash::of($this->remoteEntry($id)));

        $this->assertSame(['uploaded' => 0, 'downloaded' => 0, 'conflicted' => 0], $b->sync());
        $this->assertSame($after['trashedAt'], $b->trashedAt($id));
        $this->assertSame('SYNCED', $b->books->get($id)['book']['syncStatus']);
        $this->assertSame(1, $b->books->trashCount());
        $records = count($this->records());
        $b->sync();
        $a->sync();
        $this->assertSame($records, count($this->records()), 'nothing more to publish');

        $b->restore($id);
        $b->sync();
        $a->sync();
        $this->assertSame(null, $a->trashedAt($id));
        $this->assertSame(null, Trash::of($this->remoteEntry($id)));
        $this->assertSame(['Senhora'], array_map(static fn (array $b): string => $b['metadata']['title'], $a->books->shelf(true)));
        $this->assertSame($folders, $this->dataFolders());
    }

    public function testTrashAndAnUnseenEditOnAnotherDeviceKeepBoth(): void
    {
        $a = $this->device('a');
        $b = $this->device('b');
        $id = $a->import($this->makeEpub(['title' => 'Diva']));
        $a->sync();
        $b->sync();
        $a->trash($id);
        $b->edit($id, ['title' => 'Diva (editada)']);
        $a->sync();
        $this->assertSame(0, $b->sync()['conflicted']);
        $this->assertSame('Diva (editada)', $b->title($id));
        $this->assertTrue($b->trashedAt($id) !== null, 'the edit lands in the Trash');
        $a->sync();
        $this->assertSame('Diva (editada)', $a->title($id));
        $this->assertSame($a->trashedAt($id), $b->trashedAt($id));
        $this->assertSame(1, count($a->books->all()), 'no recovered copy');
    }

    public function testConcurrentRecordsTrashWinsAndTheEditMerges(): void
    {
        $a = $this->device('a');
        $b = $this->device('b');
        $id = $a->import($this->makeEpub(['title' => 'Iracema']));
        $a->sync();
        $b->sync();
        // Both publish without seeing the other: two live versions of the book.
        $a->edit($id, ['publisher' => 'Garnier']);
        $b->trash($id);
        $remoteBefore = $this->snapshotRemote();
        $a->sync();
        $aRecords = $this->snapshotRemote();
        $this->restoreRemote($remoteBefore);
        $b->sync();
        $this->mergeRemote($aRecords);
        $c = $this->device('c');
        $c->sync();
        $this->assertSame('Garnier', $c->books->get($id)['metadata']['publisher']);
        $this->assertSame($b->trashedAt($id), $c->trashedAt($id));
        $a->sync();
        $b->sync();
        $this->assertSame('Garnier', $b->books->get($id)['metadata']['publisher']);
        $this->assertTrue($a->trashedAt($id) !== null);
        $this->assertSame(1, count($a->books->all()));
        $this->assertSame(1, count($b->books->all()));
    }

    public function testJournalMergeTakesTheLatestTrashForEveryVersion(): void
    {
        $base = $this->entry('book-1', 2, 'Title');
        $baseMeta = $base->get('metadataSnapshot');
        $edited = Manifest::withFields($base, ['revision' => 3, 'metadataSnapshot' => $baseMeta->with(['title' => 'Other'])])->with(['mergeBase' => $baseMeta]);
        $cover = Manifest::withFields($base, ['revision' => 3, 'coverHash' => str_repeat('c', 64)])->with(['mergeBase' => $baseMeta]);
        $trashedEarly = Trash::withState($base, '2027-01-15T08:00:00Z')->with(['mergeBase' => $baseMeta]);
        $trashedLate = Trash::withState($base, '2027-01-15T08:00:00.5Z')->with(['mergeBase' => $baseMeta]);
        $root = new Commit('root', [], self::manifest([$base]));
        $merge = static fn (array ...$branches): array => Journal::merge(array_merge([$root], array_map(
            static fn (array $books, int $i): Commit => new Commit("c$i", ['root'], self::manifest($books)), $branches, array_keys($branches),
        )))->objects('books');

        // Same content trashed twice: one entry, the later time, nothing else changed.
        $books = $merge([$trashedEarly], [$trashedLate]);
        $this->assertSame(1, count($books));
        $this->assertSame('2027-01-15T08:00:00.5Z', Trash::of($books[0]));
        $this->assertSame(2, $books[0]->int('revision'));
        $this->assertFalse($books[0]->isTrue('autoMerged'));

        // An independent edit merges and stays in the Trash.
        $books = $merge([$trashedEarly], [$edited]);
        $this->assertSame(1, count($books));
        $this->assertSame('Other', $books[0]->object('metadataSnapshot')->get('title'));
        $this->assertSame('2027-01-15T08:00:00Z', Trash::of($books[0]));

        // Incompatible versions keep a copy; both are in the Trash.
        $books = $merge([$cover], [$trashedLate]);
        $this->assertSame(2, count($books));
        foreach ($books as $book) {
            $this->assertSame('2027-01-15T08:00:00.5Z', Trash::of($book));
        }

        // A tombstone wins over the Trash.
        $books = $merge([$trashedLate], [Manifest::withFields($base, ['deleted' => true])]);
        $this->assertTrue($books[0]->isTrue('deleted'));
    }

    public function testPermanentDeletionFromTheTrashReachesEveryDevice(): void
    {
        $a = $this->device('a');
        $b = $this->device('b');
        $id = $a->import($this->makeEpub(['title' => 'Lucíola']));
        $a->sync();
        $b->sync();
        $a->trash($id);
        $a->sync();
        $b->sync();
        $this->assertSame(1, $b->editor()->emptyTrash());
        $b->sync();
        $a->sync();
        $this->assertSame(null, $a->books->get($id));
        $this->assertTrue($this->remoteEntry($id)->isTrue('deleted'));
    }

    public function testThirtyDaysInTheTrashDeletesDuringTheSync(): void
    {
        $a = $this->device('a');
        $b = $this->device('b');
        $kept = $a->import($this->makeEpub(['title' => 'Kept', 'identifier' => 'urn:x:kept', 'text' => 'Kept']));
        $gone = $a->import($this->makeEpub(['title' => 'Gone', 'identifier' => 'urn:x:gone', 'text' => 'Gone']));
        $a->sync();
        $b->sync();
        $a->trash($kept);
        $a->trash($gone);
        $a->sync();
        $b->sync();
        // B brings one back on day 29; A has not heard of it yet on day 31.
        $b->now += 29 * 86400;
        $b->restore($kept);
        $b->sync();
        $a->now += 31 * 86400;
        $a->sync();
        $this->assertSame(null, $a->books->get($gone), 'deleted for good after 30 days');
        $this->assertSame(null, $a->trashedAt($kept), 'the restore made elsewhere counts');
        $this->assertTrue($this->remoteEntry($gone)->isTrue('deleted'), 'the tombstone went out with the same sync');
        $this->assertSame([], (new SyncDeletions($a->pdo))->pending('folder:test'));
        $b->sync();
        $this->assertSame(['Kept'], $b->titles());

        // A device that joins later never downloads a book due for deletion.
        $c = $this->device('c');
        $id = $a->import($this->makeEpub(['title' => 'Old', 'identifier' => 'urn:x:old', 'text' => 'Old']));
        $a->trash($id);
        $a->sync();
        $c->now = $a->now + 31 * 86400;
        $result = $c->sync();
        $this->assertSame(1, $result['downloaded'], 'only Kept');
        $this->assertSame(['Kept'], $c->titles());
        $this->assertTrue($this->remoteEntry($id)->isTrue('deleted'));
    }

    public function testAnOlderLibraryIsUpgradedOnTheFirstSync(): void
    {
        $a = $this->device('a');
        $a->import($this->makeEpub(['title' => 'Til']));
        $a->sync();
        // Rewrite the only record as v4 wrote it: no schema, schemaVersion 4.
        $marker = glob($this->remote . '/' . Journal::COMMIT_PREFIX . '*')[0];
        $recordPath = $this->remote . '/' . Journal::RECORD_PREFIX . Journal::commitId(basename($marker)) . '.json';
        $commit = Commit::decode((string) file_get_contents($recordPath));
        $old = new Commit($commit->id, $commit->parents, $commit->manifest->with(['schemaVersion' => new \Foliore\Sync\JsonNumber('4')]), 1, $commit->epoch);
        file_put_contents($recordPath, $old->encode());
        file_put_contents($marker, hash('sha256', $old->encode()));
        $this->assertFalse(str_contains($old->encode(), '"schema"'));

        $this->assertSame(['uploaded' => 0, 'downloaded' => 0, 'conflicted' => 0], $a->sync());
        $records = $this->records();
        $this->assertSame(2, count($records));
        $latest = end($records);
        $this->assertSame(2, $latest->int('schema'));
        $this->assertSame(5, $latest->object('manifest')->int('schemaVersion'));
        $this->assertSame(['uploaded' => 0, 'downloaded' => 0, 'conflicted' => 0], $a->sync());
        $this->assertSame(2, count($this->records()));
    }

    public function testRecoveredCopyOfATrashedBookStaysInTheTrash(): void
    {
        $a = $this->device('a');
        $b = $this->device('b');
        $id = $a->import($this->makeEpub(['title' => 'Helena']));
        $a->sync();
        $b->sync();
        $a->edit($id, ['title' => 'Helena (A)']);
        $b->edit($id, ['title' => 'Helena (B)']);
        $b->trash($id);
        $a->sync();
        $this->assertSame(1, $b->sync()['conflicted']);
        foreach ($b->books->all() as $book) {
            $this->assertTrue($book['book']['trashedAt'] !== null, $book['metadata']['title'] . ' is in the Trash');
        }
        $a->sync();
        $this->assertSame(2, $a->books->trashCount());
    }

    // ---------------------------------------------------------------- helpers

    /** @return array<string, string> */
    private function snapshotRemote(): array
    {
        $files = [];
        foreach (glob($this->remote . '/foliore-v4-{commit,record}-*', GLOB_BRACE) ?: [] as $path) {
            $files[basename($path)] = (string) file_get_contents($path);
        }
        return $files;
    }

    /** Puts the journal back as it was (the data folders stay). @param array<string, string> $files */
    private function restoreRemote(array $files): void
    {
        foreach (glob($this->remote . '/foliore-v4-{commit,record}-*', GLOB_BRACE) ?: [] as $path) {
            if (!isset($files[basename($path)])) {
                unlink($path);
            }
        }
        $this->mergeRemote($files);
    }

    /** @param array<string, string> $files */
    private function mergeRemote(array $files): void
    {
        foreach ($files as $name => $text) {
            file_put_contents($this->remote . '/' . $name, $text);
        }
    }

    private function entry(string $id, int $revision, string $title): JsonObject
    {
        $metadata = new JsonObject([
            'schemaVersion' => new \Foliore\Sync\JsonNumber('1'),
            'bookId' => $id,
            'title' => $title,
        ]);
        return Manifest::encodeBook([
            'bookId' => $id,
            'revision' => $revision,
            'updatedAt' => '2027-01-01T00:00:00Z',
            'updatedByDeviceId' => 'web-test',
            'originalHashSha256' => str_repeat('a', 64),
            'metadataFile' => 'foliore-v4-data-x/metadata.json',
            'originalFile' => 'foliore-v4-data-x/original.epub',
            'preparedFile' => null,
            'coverFile' => null,
            'deleted' => false,
            'metadataSnapshot' => $metadata,
        ]);
    }

    /** @param list<JsonObject> $books */
    private static function manifest(array $books): JsonObject
    {
        return new JsonObject([
            'schemaVersion' => new \Foliore\Sync\JsonNumber('5'),
            'libraryId' => 'library',
            'updatedAt' => '2027-01-01T00:00:00Z',
            'updatedByDeviceId' => 'web-test',
            'books' => $books,
        ]);
    }
}

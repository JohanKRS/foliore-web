<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Sync\Journal;
use Foliore\Sync\Json;
use Foliore\Sync\StateBundle;
use Foliore\Sync\SyncDeletions;
use Foliore\Sync\SyncError;

require_once __DIR__ . '/SyncDevice.php';

final class SyncEngineTest extends TestCase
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
    private function commits(): array
    {
        return array_values(array_filter(scandir($this->remote) ?: [], static fn (string $n): bool => str_starts_with($n, Journal::COMMIT_PREFIX)));
    }

    public function testBookTravelsToAnotherDeviceAndUnchangedSyncPublishesNothing(): void
    {
        $a = $this->device('a');
        $b = $this->device('b');
        $id = $a->import($this->makeEpub(['title' => 'Dom Casmurro', 'authors' => ['Machado de Assis'], 'date' => '1899']));
        $this->assertSame(['uploaded' => 1, 'downloaded' => 0, 'conflicted' => 0], $a->sync());
        $this->assertSame('SYNCED', $a->books->get($id)['book']['syncStatus']);
        $this->assertSame(1, count($this->commits()));

        $this->assertSame(['uploaded' => 0, 'downloaded' => 1, 'conflicted' => 0], $b->sync());
        $copy = $b->books->get($id);
        $original = $a->books->get($id);
        $this->assertSame('Dom Casmurro', $copy['metadata']['title']);
        $this->assertSame(['Machado de Assis'], $copy['metadata']['authors']);
        $this->assertSame('SYNCED', $copy['book']['syncStatus']);
        $this->assertSame($original['book']['revision'], $copy['book']['revision']);
        $this->assertSame($original['book']['originalHashSha256'], $copy['book']['originalHashSha256']);
        $this->assertSame($original['technical'], $copy['technical']);
        $this->assertSame($a->books->changes($id), $b->books->changes($id));
        $this->assertSame(
            $a->blobs->readString($original['book']['coverImagePath'], $a->key, 10_000_000),
            $b->blobs->readString($copy['book']['coverImagePath'], $b->key, 10_000_000),
        );
        $this->assertTrue($copy['book']['contentFingerprint'] !== null && $copy['book']['contentFingerprint'] === $original['book']['contentFingerprint']);

        $this->assertSame(['uploaded' => 0, 'downloaded' => 0, 'conflicted' => 0], $b->sync());
        $this->assertSame(['uploaded' => 0, 'downloaded' => 0, 'conflicted' => 0], $a->sync());
        $this->assertSame(1, count($this->commits()), 'nothing changed, nothing published');
    }

    public function testEditTravelsWithoutMovingTheEpubAgain(): void
    {
        $a = $this->device('a');
        $b = $this->device('b');
        $id = $a->import($this->makeEpub(['title' => 'Iracema']));
        $a->sync();
        $b->sync();
        $epubs = glob($this->remote . '/' . Journal::DATA_PREFIX . '*/original.epub') ?: [];
        $this->assertSame(1, count($epubs));

        $a->edit($id, ['title' => 'Iracema: lenda do Ceará', 'tags' => ['romance']]);
        $this->assertSame(['uploaded' => 1, 'downloaded' => 0, 'conflicted' => 0], $a->sync());
        $this->assertSame(1, count(glob($this->remote . '/' . Journal::DATA_PREFIX . '*/original.epub') ?: []), 'the EPUB stays where it was');
        $this->assertSame(['uploaded' => 0, 'downloaded' => 1, 'conflicted' => 0], $b->sync());
        $this->assertSame('Iracema: lenda do Ceará', $b->title($id));
        $this->assertSame(['romance'], $b->books->get($id)['metadata']['tags']);
        $this->assertSame('SYNCED', $b->books->get($id)['book']['syncStatus']);
    }

    public function testSyncInManySmallSteps(): void
    {
        $a = $this->device('a');
        $b = $this->device('b');
        foreach (['Um', 'Dois', 'Três'] as $title) {
            $a->import($this->makeEpub(['title' => $title, 'identifier' => "urn:x:$title", 'text' => "Texto $title"]));
        }
        $this->assertSame(['uploaded' => 3, 'downloaded' => 0, 'conflicted' => 0], $a->sync(0.0));
        $this->assertSame(['uploaded' => 0, 'downloaded' => 3, 'conflicted' => 0], $b->sync(0.0));
        $this->assertSame(['Dois', 'Três', 'Um'], $b->titles());
    }

    public function testDeletionHereDeletesEverywhereEvenAfterAnUnseenEdit(): void
    {
        $a = $this->device('a');
        $b = $this->device('b');
        $id = $a->import($this->makeEpub(['title' => 'Senhora']));
        $a->sync();
        $b->sync();
        $a->edit($id, ['title' => 'Senhora (edição revista)']);
        $a->sync();
        // B never saw that edit; deleting is still final.
        $b->editor()->delete([$id]);
        $this->assertSame(['folder:test' => [$id]], ['folder:test' => (new SyncDeletions($b->pdo))->pending('folder:test')]);
        $b->sync();
        $this->assertSame([], (new SyncDeletions($b->pdo))->pending('folder:test'));
        $this->assertSame(null, $b->books->get($id));
        $a->sync();
        $this->assertSame(null, $a->books->get($id), 'the other device deletes it too');
        $b->sync();
        $a->sync();
        $this->assertSame([], $a->titles());
        $this->assertSame([], $b->titles());
    }

    public function testRemoteDeletionWinsOverLocalUnsyncedEdit(): void
    {
        $a = $this->device('a');
        $b = $this->device('b');
        $id = $a->import($this->makeEpub(['title' => 'Lucíola']));
        $a->sync();
        $b->sync();
        $b->edit($id, ['title' => 'Lucíola, editado sem sync']);
        $a->editor()->delete([$id]);
        $a->sync();
        $b->sync();
        $this->assertSame([], $b->titles(), 'no recovered copy either');
        $a->sync();
        $this->assertSame([], $a->titles());
    }

    public function testIndependentEditsMerge(): void
    {
        $a = $this->device('a');
        $b = $this->device('b');
        $id = $a->import($this->makeEpub(['title' => 'Quincas Borba']));
        $a->sync();
        $b->sync();
        $a->edit($id, ['title' => 'Quincas Borba (1891)']);
        $b->edit($id, ['publisher' => 'Garnier']);
        $a->sync();
        $result = $b->sync();
        $this->assertSame(0, $result['conflicted']);
        $merged = $b->books->get($id);
        $this->assertSame('Quincas Borba (1891)', $merged['metadata']['title']);
        $this->assertSame('Garnier', $merged['metadata']['publisher']);
        $a->sync();
        $this->assertSame('Quincas Borba (1891)', $a->title($id));
        $this->assertSame('Garnier', $a->books->get($id)['metadata']['publisher']);
        $this->assertSame(['Quincas Borba (1891)'], $a->titles());
        $this->assertSame(['Quincas Borba (1891)'], $b->titles());
    }

    public function testConflictingEditsKeepARecoveredCopy(): void
    {
        $a = $this->device('a');
        $b = $this->device('b');
        $id = $a->import($this->makeEpub(['title' => 'Helena']));
        $a->sync();
        $b->sync();
        $a->edit($id, ['title' => 'Helena (A)']);
        $b->edit($id, ['title' => 'Helena (B)']);
        $a->sync();
        $this->assertSame(1, $b->sync()['conflicted']);
        $this->assertSame(['Helena (A)', 'Helena (B) (recovered conflict)'], $b->titles());
        $a->sync();
        $this->assertSame(['Helena (A)', 'Helena (B) (recovered conflict)'], $a->titles());
        $b->sync();
        $a->sync();
        $this->assertSame(2, count($a->titles()));
    }

    public function testMissingStateBundleIsRecoveredFromTheEpub(): void
    {
        $a = $this->device('a');
        $b = $this->device('b');
        $id = $a->import($this->makeEpub(['title' => 'Ubirajara', 'authors' => ['José de Alencar']]));
        $a->sync();
        foreach (glob($this->remote . '/' . Journal::DATA_PREFIX . '*/' . StateBundle::FILE_NAME) ?: [] as $bundle) {
            unlink($bundle);
        }
        // B publishes the book again with a bundle in the same sync, so A sees it complete.
        $this->assertSame(['uploaded' => 1, 'downloaded' => 1, 'conflicted' => 0], $b->sync());
        $copy = $b->books->get($id);
        $this->assertSame('Ubirajara', $copy['metadata']['title']);
        $this->assertSame(['José de Alencar'], $copy['metadata']['authors']);
        $this->assertTrue($copy['book']['coverImagePath'] !== null);
        $this->assertSame(1, count($b->books->changes($id)));
        $this->assertTrue(str_contains($b->books->changes($id)[0], 'recovered-from-remote-epub'));
        $this->assertSame(['uploaded' => 0, 'downloaded' => 0, 'conflicted' => 0], $b->sync());
        // Same version for A, now with complete files: nothing to transfer.
        $this->assertSame(['uploaded' => 0, 'downloaded' => 0, 'conflicted' => 0], $a->sync());
        $this->assertSame(['Ubirajara'], $a->titles());
    }

    public function testNewerLibraryFormatStopsTheSync(): void
    {
        $a = $this->device('a');
        $a->import($this->makeEpub(['title' => 'Til']));
        $a->sync();
        $marker = $this->commits()[0];
        $record = Journal::RECORD_PREFIX . Journal::commitId($marker) . '.json';
        $text = (string) file_get_contents($this->remote . '/' . $record);
        $text = substr($text, 0, -1) . ',"schema":2}';
        file_put_contents($this->remote . '/' . $record, $text);
        file_put_contents($this->remote . '/' . $marker, hash('sha256', $text));
        $error = $this->assertThrows(SyncError::class, fn () => $a->sync());
        $this->assertSame('unsupported', $error->reason);
    }

    public function testPublishedIndexIsCanonical(): void
    {
        $a = $this->device('a');
        $a->import($this->makeEpub(['title' => 'Canonical']));
        $a->sync();
        $record = Journal::RECORD_PREFIX . Journal::commitId($this->commits()[0]) . '.json';
        $commit = Json::decodeObject((string) file_get_contents($this->remote . '/' . $record));
        $manifest = $commit->object('manifest');
        $this->assertSame(['schemaVersion', 'libraryId', 'updatedAt', 'updatedByDeviceId', 'deviceName', 'books'], array_keys($manifest->fields));
        $book = $manifest->objects('books')[0];
        $this->assertSame(['bookId', 'revision', 'updatedAt', 'updatedByDeviceId', 'originalHashSha256', 'metadataFile', 'originalFile',
            'preparedFile', 'coverFile', 'deleted', 'metadataSnapshot', 'coverHash', 'files', 'stateBundleFile'], array_keys($book->fields));
        $this->assertSame(['path', 'name', 'mimeType', 'sizeBytes', 'modifiedAtEpochMillis', 'sha256'], array_keys($book->objects('files')[0]->fields));
    }
}

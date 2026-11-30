<?php

declare(strict_types=1);

namespace Foliore\Sync;

/**
 * The library index as PortableLibrarySyncEngine.kt reads and writes it:
 * LibraryManifestSnapshot, ManifestBookSnapshot, ManifestFileSnapshot and
 * MetadataSnapshot decoded the way kotlinx decodes them (unknown keys ignored,
 * a missing or mistyped required field rejects the whole index) and encoded
 * again with encodeDefaults off. After this, two entries are equal exactly
 * when the app's data classes would be.
 */
final class Manifest
{
    /** The version this client writes: 5 adds the Trash (docs/trash.md). */
    public const SCHEMA = 5;
    /** The oldest version it reads. */
    public const OLDEST_SCHEMA = 4;
    public const DEVICE_NAME = 'Foliore Web';

    /**
     * Every book entry of a merged index, canonical and validated
     * (LibraryManifestSnapshot.validate()).
     *
     * @return list<JsonObject>
     */
    public static function books(JsonObject $manifest): array
    {
        $schema = self::long($manifest, 'schemaVersion');
        if ($schema === null || !is_string($manifest->get('libraryId')) || !is_string($manifest->get('updatedAt'))
            || !is_string($manifest->get('updatedByDeviceId')) || !is_array($manifest->get('books'))
            || ($manifest->has('deviceName') && !($manifest->get('deviceName') === null || is_string($manifest->get('deviceName'))))) {
            throw new SyncError('failed', 'Invalid library index');
        }
        if ($schema < self::OLDEST_SCHEMA || $schema > self::SCHEMA) {
            throw new SyncError('unsupported', 'Unsupported library version');
        }
        $books = [];
        $seen = [];
        foreach ($manifest->get('books') as $item) {
            $book = $item instanceof JsonObject ? self::book($item) : null;
            if ($book === null) {
                throw new SyncError('failed', 'Invalid library index entry');
            }
            $id = (string) $book->get('bookId');
            if (isset($seen[$id])) {
                throw new SyncError('failed', 'Duplicate book IDs');
            }
            $seen[$id] = true;
            if (!RemotePath::isSafeId($id)) {
                throw new SyncError('failed', 'Unsafe book ID');
            }
            $paths = [$book->get('metadataFile'), $book->get('originalFile'), $book->get('preparedFile'), $book->get('coverFile'), $book->get('stateBundleFile')];
            foreach ($book->objects('files') as $file) {
                $paths[] = $file->get('path');
            }
            foreach (array_filter($paths, 'is_string') as $path) {
                try {
                    RemotePath::normalize($path);
                } catch (\InvalidArgumentException) {
                    throw new SyncError('failed', 'Invalid remote path');
                }
            }
            $books[] = $book;
        }
        return $books;
    }

    /** ManifestBookSnapshot, or null when kotlinx would refuse it. */
    public static function book(JsonObject $item): ?JsonObject
    {
        $revision = self::long($item, 'revision');
        foreach (['bookId', 'updatedAt', 'updatedByDeviceId', 'originalHashSha256', 'metadataFile', 'originalFile'] as $key) {
            if (!is_string($item->get($key))) {
                return null;
            }
        }
        foreach (['preparedFile', 'coverFile'] as $key) {
            if (!$item->has($key) || !self::isTextOrNull($item->get($key))) {
                return null;
            }
        }
        foreach (['conflictOriginId', 'coverHash', 'stateBundleFile', 'trashedAt'] as $key) {
            if (!self::isTextOrNull($item->get($key))) {
                return null;
            }
        }
        if ($revision === null || !is_bool($item->get('deleted')) || ($item->has('autoMerged') && !is_bool($item->get('autoMerged')))
            || ($item->has('files') && !is_array($item->get('files')))) {
            return null;
        }
        $snapshot = null;
        if ($item->get('metadataSnapshot') !== null) {
            $snapshot = $item->get('metadataSnapshot') instanceof JsonObject ? self::metadataSnapshot($item->get('metadataSnapshot')) : null;
            if ($snapshot === null) {
                return null;
            }
        }
        $files = [];
        foreach ($item->list('files') as $value) {
            $file = $value instanceof JsonObject ? self::file($value) : null;
            if ($file === null) {
                return null;
            }
            $files[] = $file;
        }
        return self::encodeBook([
            'bookId' => $item->get('bookId'),
            'revision' => $revision,
            'updatedAt' => $item->get('updatedAt'),
            'updatedByDeviceId' => $item->get('updatedByDeviceId'),
            'originalHashSha256' => $item->get('originalHashSha256'),
            'metadataFile' => $item->get('metadataFile'),
            'originalFile' => $item->get('originalFile'),
            'preparedFile' => $item->get('preparedFile'),
            'coverFile' => $item->get('coverFile'),
            'deleted' => $item->get('deleted'),
            'conflictOriginId' => $item->get('conflictOriginId'),
            'metadataSnapshot' => $snapshot,
            'coverHash' => $item->get('coverHash'),
            'autoMerged' => $item->get('autoMerged') === true,
            'files' => $files,
            'stateBundleFile' => $item->get('stateBundleFile'),
            'trashedAt' => $item->get('trashedAt'),
        ]);
    }

    /**
     * Encodes a ManifestBookSnapshot from its fields, leaving out the ones
     * that hold their default value.
     *
     * @param array{bookId: string, revision: int, updatedAt: string, updatedByDeviceId: string, originalHashSha256: string, metadataFile: string, originalFile: string, preparedFile: ?string, coverFile: ?string, deleted: bool, conflictOriginId?: ?string, metadataSnapshot?: ?JsonObject, coverHash?: ?string, autoMerged?: bool, files?: list<JsonObject>, stateBundleFile?: ?string, trashedAt?: ?string} $fields
     */
    public static function encodeBook(array $fields): JsonObject
    {
        $book = new JsonObject([
            'bookId' => $fields['bookId'],
            'revision' => new JsonNumber((string) $fields['revision']),
            'updatedAt' => $fields['updatedAt'],
            'updatedByDeviceId' => $fields['updatedByDeviceId'],
            'originalHashSha256' => $fields['originalHashSha256'],
            'metadataFile' => $fields['metadataFile'],
            'originalFile' => $fields['originalFile'],
            'preparedFile' => $fields['preparedFile'],
            'coverFile' => $fields['coverFile'],
            'deleted' => $fields['deleted'],
        ]);
        if (($fields['conflictOriginId'] ?? null) !== null) {
            $book->set('conflictOriginId', $fields['conflictOriginId']);
        }
        if (($fields['metadataSnapshot'] ?? null) !== null) {
            $book->set('metadataSnapshot', $fields['metadataSnapshot']);
        }
        if (($fields['coverHash'] ?? null) !== null) {
            $book->set('coverHash', $fields['coverHash']);
        }
        if (($fields['autoMerged'] ?? false) === true) {
            $book->set('autoMerged', true);
        }
        if (($fields['files'] ?? []) !== []) {
            $book->set('files', array_values($fields['files']));
        }
        if (($fields['stateBundleFile'] ?? null) !== null) {
            $book->set('stateBundleFile', $fields['stateBundleFile']);
        }
        if (($fields['trashedAt'] ?? null) !== null) {
            $book->set('trashedAt', $fields['trashedAt']);
        }
        return $book;
    }

    /** A copy of a canonical entry with some fields changed, still canonical. @param array<string, mixed> $changes */
    public static function withFields(JsonObject $book, array $changes): JsonObject
    {
        $fields = [
            'bookId' => $book->get('bookId'),
            'revision' => (int) $book->int('revision'),
            'updatedAt' => $book->get('updatedAt'),
            'updatedByDeviceId' => $book->get('updatedByDeviceId'),
            'originalHashSha256' => $book->get('originalHashSha256'),
            'metadataFile' => $book->get('metadataFile'),
            'originalFile' => $book->get('originalFile'),
            'preparedFile' => $book->get('preparedFile'),
            'coverFile' => $book->get('coverFile'),
            'deleted' => $book->get('deleted') === true,
            'conflictOriginId' => $book->get('conflictOriginId'),
            'metadataSnapshot' => $book->object('metadataSnapshot'),
            'coverHash' => $book->get('coverHash'),
            'autoMerged' => $book->get('autoMerged') === true,
            'files' => $book->objects('files'),
            'stateBundleFile' => $book->get('stateBundleFile'),
            'trashedAt' => Trash::of($book),
        ];
        return self::encodeBook(array_replace($fields, $changes));
    }

    /** ManifestFileSnapshot, or null when kotlinx would refuse it. */
    public static function file(JsonObject $item): ?JsonObject
    {
        $size = self::long($item, 'sizeBytes');
        $modified = self::long($item, 'modifiedAtEpochMillis');
        if (!is_string($item->get('path')) || !is_string($item->get('name')) || !is_string($item->get('mimeType'))
            || $size === null || $modified === null || !self::isTextOrNull($item->get('sha256'))) {
            return null;
        }
        return self::encodeFile($item->get('path'), $item->get('name'), $item->get('mimeType'), $size, $modified, $item->get('sha256'));
    }

    public static function encodeFile(string $path, string $name, string $mimeType, int $size, int $modifiedMillis, ?string $sha256): JsonObject
    {
        $file = new JsonObject([
            'path' => $path,
            'name' => $name,
            'mimeType' => $mimeType,
            'sizeBytes' => new JsonNumber((string) $size),
            'modifiedAtEpochMillis' => new JsonNumber((string) $modifiedMillis),
        ]);
        if ($sha256 !== null) {
            $file->set('sha256', $sha256);
        }
        return $file;
    }

    /** MetadataSnapshot decoded and encoded again, or null when kotlinx would refuse it. */
    public static function metadataSnapshot(JsonObject $item): ?JsonObject
    {
        $metadata = StateBundle::metadataFromSnapshot($item);
        $schema = self::long($item, 'schemaVersion');
        $revision = self::long($item, 'revision');
        foreach (['bookId', 'updatedAt', 'updatedByDeviceId', 'originalHashSha256'] as $key) {
            if (!is_string($item->get($key))) {
                return null;
            }
        }
        if ($metadata === null || $schema === null || $schema < -2147483648 || $schema > 2147483647 || $revision === null) {
            return null;
        }
        $snapshot = StateBundle::metadataSnapshot([
            'id' => $item->get('bookId'),
            'revision' => $revision,
            'updatedAt' => $item->get('updatedAt'),
            'updatedByDeviceId' => $item->get('updatedByDeviceId'),
            'originalHashSha256' => $item->get('originalHashSha256'),
            'status' => $metadata['status'],
        ], $metadata);
        return $snapshot->with(['schemaVersion' => new JsonNumber((string) $schema)]);
    }

    /** One file of an entry, by path. */
    public static function fileAt(JsonObject $book, ?string $path): ?JsonObject
    {
        if ($path === null) {
            return null;
        }
        foreach ($book->objects('files') as $file) {
            if ($file->get('path') === $path) {
                return $file;
            }
        }
        return null;
    }

    /** ManifestFileSnapshot.hasSameSignatureAs: path, type, size and a known, equal checksum. */
    public static function sameSignature(?JsonObject $a, ?JsonObject $b): bool
    {
        return $a !== null && $b !== null && $a->get('path') === $b->get('path') && $a->get('mimeType') === $b->get('mimeType')
            && $a->int('sizeBytes') === $b->int('sizeBytes') && $a->get('sha256') !== null && $a->get('sha256') === $b->get('sha256');
    }

    public static function hasDifferentPaths(JsonObject $current, JsonObject $expected): bool
    {
        foreach (['metadataFile', 'originalFile', 'preparedFile', 'coverFile', 'stateBundleFile'] as $key) {
            if ($current->get($key) !== $expected->get($key)) {
                return true;
            }
        }
        $currentPaths = self::paths($current);
        $expectedPaths = self::paths($expected);
        return $currentPaths !== [] && $expectedPaths !== [] && $currentPaths !== $expectedPaths;
    }

    public static function hasDifferentSignatures(JsonObject $current, JsonObject $expected): bool
    {
        if ($current->objects('files') === [] || $expected->objects('files') === []) {
            return false;
        }
        if (self::paths($current) !== self::paths($expected)) {
            return true;
        }
        foreach ($expected->objects('files') as $file) {
            if (!self::sameSignature(self::fileAt($current, (string) $file->get('path')), $file)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The library index this device publishes: LibraryManifestSnapshot with
     * encodeDefaults off (no empty prompt list, no empty reading state).
     *
     * @param list<JsonObject> $aiCoverPrompts
     * @param list<JsonObject> $books
     */
    public static function encode(string $libraryId, string $updatedAt, string $deviceId, array $aiCoverPrompts, ReadingState $reading, array $books): JsonObject
    {
        $manifest = new JsonObject([
            'schemaVersion' => new JsonNumber((string) self::SCHEMA),
            'libraryId' => $libraryId,
            'updatedAt' => $updatedAt,
            'updatedByDeviceId' => $deviceId,
        ]);
        if ($aiCoverPrompts !== []) {
            $manifest->set('aiCoverPrompts', array_values($aiCoverPrompts));
        }
        if (!$reading->isEmpty()) {
            $manifest->set('readingState', $reading->encodeCompact());
        }
        $manifest->set('deviceName', self::DEVICE_NAME);
        $manifest->set('books', array_values($books));
        return $manifest;
    }

    /**
     * AI cover prompts as the app keeps them (AiCoverPromptRepository): the
     * latest record per id, oldest first, at most 250 (see Ai\CoverPrompts).
     *
     * @param list<mixed> $records
     * @return list<JsonObject>
     */
    public static function aiCoverPrompts(array $records): array
    {
        $latest = [];
        foreach ($records as $record) {
            if (!$record instanceof JsonObject || !is_string($record->get('id')) || self::long($record, 'selectedAtEpochMillis') === null) {
                continue;
            }
            $id = $record->get('id');
            if (!isset($latest[$id]) || (int) $latest[$id]->int('selectedAtEpochMillis') < (int) $record->int('selectedAtEpochMillis')) {
                $latest[$id] = $record;
            }
        }
        $records = array_values($latest);
        usort($records, static fn (JsonObject $a, JsonObject $b): int => ((int) $a->int('selectedAtEpochMillis') <=> (int) $b->int('selectedAtEpochMillis'))
            ?: Json::compareText((string) $a->get('id'), (string) $b->get('id')));
        return array_slice($records, -250);
    }

    /** @return list<string> sorted file paths */
    private static function paths(JsonObject $book): array
    {
        $paths = array_values(array_unique(array_map(static fn (JsonObject $f): string => (string) $f->get('path'), $book->objects('files'))));
        sort($paths, SORT_STRING);
        return $paths;
    }

    /** A Long field: an integer literal, as kotlinx requires. */
    private static function long(JsonObject $item, string $key): ?int
    {
        $value = $item->get($key);
        if (!$value instanceof JsonNumber || preg_match('/^-?\d{1,19}$/D', $value->literal) !== 1) {
            return null;
        }
        $number = filter_var($value->literal, FILTER_VALIDATE_INT);
        return $number === false ? null : $number;
    }

    private static function isTextOrNull(mixed $value): bool
    {
        return $value === null || is_string($value);
    }
}

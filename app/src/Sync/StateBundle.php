<?php

declare(strict_types=1);

namespace Foliore\Sync;

/**
 * book-state.zip: a book's metadata.json, technical.json, changes.jsonl and
 * covers, the way PortableLibrarySyncEngine.kt writes and reads it. The web
 * writes it uncompressed with fixed dates, so the same state always gives the
 * same bytes and an unchanged book is never uploaded again.
 */
final class StateBundle
{
    public const FILE_NAME = 'book-state.zip';
    public const MIME_TYPE = 'application/zip';
    public const ENTRIES = ['metadata.json', 'technical.json', 'changes.jsonl', 'cover_original.jpg', 'cover_thumb.jpg'];
    private const ENTRY_BYTES = 32 * 1024 * 1024;
    private const EXPANDED_BYTES = 512 * 1024 * 1024;

    /** PortableSnapshots.metadata(book, metadata) */
    public static function metadataSnapshot(array $book, array $metadata): JsonObject
    {
        return new JsonObject([
            'schemaVersion' => new JsonNumber('1'),
            'bookId' => $book['id'],
            'revision' => new JsonNumber((string) $book['revision']),
            'updatedAt' => $book['updatedAt'],
            'updatedByDeviceId' => $book['updatedByDeviceId'],
            'title' => $metadata['title'],
            'subtitle' => $metadata['subtitle'],
            'authors' => array_values($metadata['authors']),
            'sortAuthor' => $metadata['sortAuthor'],
            'language' => $metadata['language'],
            'publisher' => $metadata['publisher'],
            'publishedDate' => $metadata['publishedDate'],
            'description' => $metadata['description'],
            'tags' => array_values($metadata['tags']),
            'isbn' => $metadata['isbn'],
            'identifiers' => new JsonObject(array_map('strval', $metadata['identifiers'])),
            'seriesName' => $metadata['seriesName'],
            'seriesIndex' => $metadata['seriesIndex'] === null ? null : JsonNumber::double((float) $metadata['seriesIndex']),
            'originalHashSha256' => $book['originalHashSha256'],
            'status' => $book['status'],
        ]);
    }

    /** PortableSnapshots.technical(info) */
    public static function technicalSnapshot(string $bookId, array $technical): JsonObject
    {
        return new JsonObject([
            'schemaVersion' => new JsonNumber('1'),
            'bookId' => $bookId,
            'epubVersion' => $technical['epubVersion'],
            'opfPath' => $technical['opfPath'],
            'navPath' => $technical['navPath'],
            'ncxPath' => $technical['ncxPath'],
            'coverHref' => $technical['coverHref'],
            'packageIdentifier' => $technical['packageIdentifier'],
            'hasNav' => (bool) $technical['hasNav'],
            'hasNcx' => (bool) $technical['hasNcx'],
            'manifestItemCount' => new JsonNumber((string) (int) $technical['manifestItemCount']),
            'spineItemCount' => new JsonNumber((string) (int) $technical['spineItemCount']),
            'warnings' => array_values($technical['warnings']),
            'errors' => array_values($technical['errors']),
        ]);
    }

    /** A MetadataSnapshot read back into the web's metadata fields; null when a field kotlinx requires is missing or of the wrong type. */
    public static function metadataFromSnapshot(JsonObject $snapshot): ?array
    {
        $text = static fn (string $key): mixed => $snapshot->has($key) && ($snapshot->get($key) === null || is_string($snapshot->get($key))) ? $snapshot->get($key) : false;
        $fields = [];
        foreach (['subtitle', 'sortAuthor', 'language', 'publisher', 'publishedDate', 'description', 'isbn', 'seriesName'] as $key) {
            $fields[$key] = $text($key);
            if ($fields[$key] === false) {
                return null;
            }
        }
        $title = $snapshot->get('title');
        $status = $snapshot->get('status');
        $authors = $snapshot->get('authors');
        $tags = $snapshot->get('tags');
        $identifiers = $snapshot->get('identifiers');
        $seriesIndex = $snapshot->get('seriesIndex');
        if (!is_string($title) || !is_string($status) || !self::isTextList($authors) || !self::isTextList($tags) || !$identifiers instanceof JsonObject
            || !($seriesIndex === null || $seriesIndex instanceof JsonNumber) || !$snapshot->has('seriesIndex')) {
            return null;
        }
        $map = [];
        foreach ($identifiers->fields as $key => $value) {
            if (!is_string($value)) {
                return null;
            }
            $map[(string) $key] = $value;
        }
        return [
            'title' => $title,
            'subtitle' => $fields['subtitle'],
            'authors' => $authors,
            'sortAuthor' => $fields['sortAuthor'],
            'language' => $fields['language'],
            'publisher' => $fields['publisher'],
            'publishedDate' => $fields['publishedDate'],
            'description' => $fields['description'],
            'tags' => $tags,
            'isbn' => $fields['isbn'],
            'identifiers' => $map,
            'seriesName' => $fields['seriesName'],
            'seriesIndex' => $seriesIndex?->toFloat(),
            'source' => $status === 'IMPORTED' ? 'EPUB' : 'MANUAL',
            'status' => $status,
        ];
    }

    public static function technicalFromSnapshot(JsonObject $snapshot): ?array
    {
        foreach (['epubVersion', 'navPath', 'ncxPath', 'coverHref', 'packageIdentifier'] as $key) {
            if (!$snapshot->has($key) || !($snapshot->get($key) === null || is_string($snapshot->get($key)))) {
                return null;
            }
        }
        if (!is_string($snapshot->get('opfPath')) || !is_bool($snapshot->get('hasNav')) || !is_bool($snapshot->get('hasNcx'))
            || $snapshot->int('manifestItemCount') === null || $snapshot->int('spineItemCount') === null
            || !self::isTextList($snapshot->get('warnings')) || !self::isTextList($snapshot->get('errors'))) {
            return null;
        }
        return [
            'epubVersion' => $snapshot->get('epubVersion'),
            'opfPath' => $snapshot->get('opfPath'),
            'navPath' => $snapshot->get('navPath'),
            'ncxPath' => $snapshot->get('ncxPath'),
            'coverHref' => $snapshot->get('coverHref'),
            'packageIdentifier' => $snapshot->get('packageIdentifier'),
            'hasNav' => $snapshot->get('hasNav'),
            'hasNcx' => $snapshot->get('hasNcx'),
            'manifestItemCount' => $snapshot->int('manifestItemCount'),
            'spineItemCount' => $snapshot->int('spineItemCount'),
            'warnings' => $snapshot->get('warnings'),
            'errors' => $snapshot->get('errors'),
        ];
    }

    /**
     * Writes a stored (uncompressed) ZIP with the given entries in the app's
     * order and one fixed modification time.
     *
     * @param array<string, string> $entries
     */
    public static function build(array $entries, int $time): string
    {
        $time = max($time, 315532800);
        [$year, $month, $day, $hours, $minutes, $seconds] = array_map('intval', explode(' ', gmdate('Y n j G i s', $time)));
        $dosTime = ($hours << 11) | ($minutes << 5) | intdiv($seconds, 2);
        $dosDate = (($year - 1980) << 9) | ($month << 5) | $day;
        $local = '';
        $central = '';
        $count = 0;
        foreach (self::ENTRIES as $name) {
            if (!isset($entries[$name])) {
                continue;
            }
            $data = $entries[$name];
            $crc = crc32($data);
            $size = strlen($data);
            $offset = strlen($local);
            $local .= pack('VvvvvvVVVvv', 0x04034b50, 10, 0, 0, $dosTime, $dosDate, $crc, $size, $size, strlen($name), 0) . $name . $data;
            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 10, 0, 0, $dosTime, $dosDate, $crc, $size, $size, strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
            $count++;
        }
        return $local . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($central), strlen($local), 0);
    }

    /**
     * Reads a bundle written by the app or the web. Only the known entries,
     * each once, within the app's size limits.
     *
     * @return array<string, string>
     */
    public static function read(string $path): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            throw new SyncError('failed', 'Invalid state bundle');
        }
        try {
            $entries = [];
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = $stat === false ? '' : (string) $stat['name'];
                if (!in_array($name, self::ENTRIES, true) || isset($entries[$name]) || $stat['size'] > self::ENTRY_BYTES) {
                    throw new SyncError('failed', 'Invalid state bundle entry');
                }
                $total += (int) $stat['size'];
                if ($total > self::EXPANDED_BYTES) {
                    throw new SyncError('failed', 'Invalid state bundle entry');
                }
                $data = $zip->getFromIndex($i);
                if ($data === false || strlen($data) !== (int) $stat['size']) {
                    throw new SyncError('failed', 'Invalid state bundle entry');
                }
                $entries[$name] = $data;
            }
            return $entries;
        } finally {
            $zip->close();
        }
    }

    private static function isTextList(mixed $value): bool
    {
        if (!is_array($value)) {
            return false;
        }
        foreach ($value as $item) {
            if (!is_string($item)) {
                return false;
            }
        }
        return true;
    }
}

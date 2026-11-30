<?php

declare(strict_types=1);

namespace Foliore\Sync;

use Foliore\Library\Reading;
use Foliore\Storage\Database;
use Foliore\Storage\Settings;
use PDO;

/**
 * The light path for reading positions and bookmarks (docs/reading-channel.md):
 * one small file per device next to the synced library, written when the
 * person leaves a book and read when a book opens, without a full sync.
 */
final class ReadingChannel
{
    public const PREFIX = 'foliore-reading-';
    public const FORMAT = 'foliore-reading';
    public const VERSION = 1;
    public const MAX_BYTES = 2 * 1024 * 1024;
    private const MIME = 'application/json';
    private const PUSHED = 'reading.channel.pushed';
    private const SEEN = 'reading.channel.seen';
    private const DEVICES = 'reading.channel.devices';
    private const LEASE = 'reading.channel.lease';
    private const AGAIN = 'reading.channel.again';
    private const LEASE_MILLIS = 60_000;

    /**
     * @param \Closure(): int $nowMillis
     * @param \Closure(): array<string, true> $liveBookIds the books in this library
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly DriveClient $drive,
        private readonly Settings $settings,
        private readonly Reading $reading,
        private readonly string $deviceId,
        private readonly string $deviceName,
        private readonly \Closure $nowMillis,
        private readonly \Closure $liveBookIds,
    ) {
    }

    /** Whether a name is one of these files, which never count as a library. */
    public static function isReadingFile(string $name): bool
    {
        return str_starts_with($name, self::PREFIX) && str_ends_with($name, '.json');
    }

    /**
     * Writes this device's file when its reading state changed since the
     * last push. Returns false when there was nothing to write, no library to
     * write next to, or another push from here is under way (it writes again
     * when it ends).
     */
    public function push(): bool
    {
        if (!$this->acquire()) {
            return false;
        }
        $pushed = false;
        try {
            do {
                $this->settings->delete(self::AGAIN);
                $pushed = $this->pushOnce() || $pushed;
            } while ($this->settings->get(self::AGAIN) === '1');
        } finally {
            $this->settings->delete(self::LEASE);
        }
        return $pushed;
    }

    /**
     * Merges the other devices' files that changed since they were last read.
     * Returns true when the reading state here changed.
     */
    public function pull(): bool
    {
        $root = $this->drive->listChildren(DriveClient::APP_DATA_ROOT);
        if (!self::hasLibrary($root)) {
            return false;
        }
        $libraryId = $this->settings->get('sync.libraryId');
        $seen = json_decode((string) $this->settings->get(self::SEEN, '{}'), true);
        $seen = is_array($seen) ? $seen : [];
        $devices = json_decode((string) $this->settings->get(self::DEVICES, '{}'), true);
        $devices = is_array($devices) ? $devices : [];
        $own = $this->fileName();
        $current = [];
        $download = [];
        foreach ($root as $file) {
            if ($file['mimeType'] === DriveClient::FOLDER_MIME_TYPE || !self::isReadingFile($file['name']) || $file['name'] === $own) {
                continue;
            }
            $mark = $file['version'] . '/' . $file['modifiedTime'] . '/' . $file['size'];
            $current[$file['id']] = $mark;
            if (($seen[$file['id']] ?? null) !== $mark && (int) ($file['size'] ?? 0) <= self::MAX_BYTES) {
                $download[] = $file['id'];
            }
        }
        $changed = false;
        foreach ($download === [] ? [] : $this->drive->readTexts($download) as $text) {
            $file = self::decodeFile($text, $libraryId);
            if ($file === null) {
                continue;
            }
            if ($file['deviceName'] !== null) {
                $devices[$file['deviceId']] = $file['deviceName'];
            }
            $changed = $this->reading->merge($file['state']) || $changed;
        }
        $this->settings->set(self::SEEN, json_encode((object) $current, JSON_THROW_ON_ERROR));
        $this->settings->set(self::DEVICES, json_encode((object) array_slice($devices, -64, null, true), JSON_THROW_ON_ERROR));
        return $changed;
    }

    /** Names other devices gave themselves in their files, by device id. @return array<string, string> */
    public static function deviceNames(Settings $settings): array
    {
        $devices = json_decode((string) $settings->get(self::DEVICES, '{}'), true);
        return is_array($devices) ? array_filter($devices, 'is_string') : [];
    }

    /**
     * The records of a reading file, or null when it is not one this version
     * reads (another format, a newer version, another library).
     *
     * @return array{deviceId: string, deviceName: ?string, state: ReadingState}|null
     */
    public static function decodeFile(string $text, ?string $libraryId): ?array
    {
        if (strlen($text) > self::MAX_BYTES) {
            return null;
        }
        try {
            $file = Json::decodeObject($text);
        } catch (\Throwable) {
            return null;
        }
        if ($file->get('format') !== self::FORMAT || $file->int('version') !== self::VERSION || !is_string($file->get('deviceId'))) {
            return null;
        }
        if ($libraryId !== null && is_string($file->get('libraryId')) && $file->get('libraryId') !== $libraryId) {
            return null;
        }
        $name = $file->get('deviceName');
        return [
            'deviceId' => $file->get('deviceId'),
            'deviceName' => is_string($name) && $name !== '' ? mb_substr($name, 0, 80) : null,
            'state' => ReadingState::of(
                array_values(array_filter($file->list('positions'), static fn (mixed $r): bool => $r instanceof JsonObject)),
                array_values(array_filter($file->list('bookmarks'), static fn (mixed $r): bool => $r instanceof JsonObject)),
            ),
        ];
    }

    /**
     * Whether the store holds a library to write next to: a commit, newer
     * than the deletion marker when there is one (deleting the library
     * writes a new marker and removes the rest; recreating it keeps the
     * marker and writes new commits).
     *
     * @param list<array{name: string, modifiedTime: ?string}> $root
     */
    private static function hasLibrary(array $root): bool
    {
        $marker = null;
        foreach ($root as $file) {
            if ($file['name'] === Journal::DELETION_MARKER) {
                $time = DriveClient::timeMillis($file['modifiedTime']);
                $marker = $marker === null ? $time : max($marker, $time);
            }
        }
        foreach ($root as $file) {
            if (str_starts_with($file['name'], Journal::COMMIT_PREFIX)
                && ($marker === null || DriveClient::timeMillis($file['modifiedTime']) > $marker)) {
                return true;
            }
        }
        return false;
    }

    private function pushOnce(): bool
    {
        $libraryId = $this->settings->get('sync.libraryId');
        if ($libraryId === null) {
            return false; // never synced with this library
        }
        $state = $this->reading->state()->forBooks(($this->liveBookIds)());
        $digest = hash('sha256', $libraryId . "\n" . Json::encode($state->encode()));
        $root = $this->drive->listChildren(DriveClient::APP_DATA_ROOT);
        if (!self::hasLibrary($root)) {
            return false;
        }
        $own = array_values(array_filter($root, fn (array $f): bool => $f['name'] === $this->fileName() && $f['mimeType'] !== DriveClient::FOLDER_MIME_TYPE));
        if ($own !== [] && $this->settings->get(self::PUSHED) === $digest) {
            return false;
        }
        usort($own, static fn (array $a, array $b): int => strcmp((string) $b['modifiedTime'], (string) $a['modifiedTime']));
        $text = Json::encode(new JsonObject([
            'format' => self::FORMAT,
            'version' => new JsonNumber((string) self::VERSION),
            'libraryId' => $libraryId,
            'deviceId' => $this->deviceId,
            'deviceName' => mb_substr($this->deviceName, 0, 80),
            'updatedAt' => new JsonNumber((string) ($this->nowMillis)()),
            'positions' => $state->positions,
            'bookmarks' => $state->bookmarks,
        ]));
        if ($own === []) {
            $this->drive->uploadText(DriveClient::APP_DATA_ROOT, $this->fileName(), self::MIME, $text);
        } else {
            $this->drive->updateText($own[0]['id'], self::MIME, $text);
            if (count($own) > 1) {
                $this->drive->deleteMany(array_map(static fn (array $f): string => $f['id'], array_slice($own, 1)));
            }
        }
        $this->settings->set(self::PUSHED, $digest);
        return true;
    }

    private function fileName(): string
    {
        return self::PREFIX . $this->deviceId . '.json';
    }

    /** One push at a time from this server, so the file is never created twice. */
    private function acquire(): bool
    {
        return Database::transaction($this->pdo, function (): bool {
            $now = ($this->nowMillis)();
            if ((int) $this->settings->get(self::LEASE, '0') > $now) {
                $this->settings->set(self::AGAIN, '1');
                return false;
            }
            $this->settings->set(self::LEASE, (string) ($now + self::LEASE_MILLIS));
            return true;
        });
    }
}

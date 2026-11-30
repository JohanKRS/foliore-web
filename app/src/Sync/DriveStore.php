<?php

declare(strict_types=1);

namespace Foliore\Sync;

/**
 * The synced library in Google Drive's hidden app folder, like
 * GoogleDriveAppDataRemoteLibraryStore.kt: paths become folders and files,
 * listings are cached for one request, and journal records (which never
 * change) are cached by file id, version and checksum.
 */
final class DriveStore implements RemoteStore
{
    /** @var array<string, string> folder ids by path */
    private array $folders = ['' => DriveClient::APP_DATA_ROOT];
    /** @var array<string, list<array>> */
    private array $children = [];
    /** @var array<string, array> */
    private array $uploaded = [];

    public function __construct(
        private readonly DriveClient $drive,
        private readonly string $scope,
        private readonly ?RecordCache $cache = null,
    ) {
    }

    public function scope(): string
    {
        return $this->scope;
    }

    public function listRootEntries(): array
    {
        $children = $this->drive->listChildren(DriveClient::APP_DATA_ROOT);
        $this->children[DriveClient::APP_DATA_ROOT] = $children;
        $counts = [];
        foreach ($children as $child) {
            $counts[$child['name']] = ($counts[$child['name']] ?? 0) + 1;
            if ($counts[$child['name']] > 1 && str_starts_with($child['name'], 'foliore-v4-')) {
                throw new SyncError('failed', 'Ambiguous sync objects');
            }
        }
        $this->cache?->retain(array_values(array_filter(array_map([self::class, 'cacheKey'], $children))));
        return array_map(static fn (array $c): RemoteEntry => new RemoteEntry(
            $c['name'],
            $c['mimeType'] === DriveClient::FOLDER_MIME_TYPE,
            DriveClient::timeMillis($c['modifiedTime']),
        ), $children);
    }

    public function readText(string $path): ?string
    {
        return $this->readTexts([$path])[$path];
    }

    public function readTexts(array $paths): array
    {
        $texts = [];
        $wanted = [];
        foreach ($paths as $path) {
            $file = $this->findFile($path);
            if ($file === null) {
                $texts[$path] = null;
                continue;
            }
            $key = self::cacheKey($file);
            $cached = $key !== null ? $this->cache?->get($key) : null;
            if ($cached !== null && strlen($cached) === (int) $file['size'] && hash('sha256', $cached) === $file['sha256Checksum']) {
                $texts[$path] = $cached;
                continue;
            }
            $wanted[$path] = $file;
        }
        $downloaded = $this->drive->readTexts(array_values(array_map(static fn (array $f): string => $f['id'], $wanted)));
        foreach ($wanted as $path => $file) {
            $text = $downloaded[$file['id']];
            $key = self::cacheKey($file);
            if ($key !== null) {
                if (strlen($text) !== (int) $file['size'] || hash('sha256', $text) !== $file['sha256Checksum']) {
                    throw new SyncError('changed', 'Drive journal content changed or checksum mismatch; retry sync');
                }
                $this->cache?->put($key, $text);
            }
            $texts[$path] = $text;
        }
        return $texts;
    }

    public function writeText(string $path, string $text, string $mimeType = 'application/json'): void
    {
        $parentId = $this->ensureFolder(RemotePath::parent($path));
        $existing = $this->existingFiles($path, $parentId);
        $uploaded = $this->drive->uploadText($parentId, RemotePath::name($path), $mimeType, $text);
        $this->deleteReplaced($existing, $uploaded);
        unset($this->children[$parentId]);
    }

    public function replaceFile(string $path, string $source, string $mimeType): void
    {
        $parentId = $this->ensureFolder(RemotePath::parent($path));
        $existing = $this->existingFiles($path, $parentId);
        $uploaded = $this->drive->uploadFile($parentId, RemotePath::name($path), $mimeType, $source);
        $this->uploaded[RemotePath::normalize($path)] = $uploaded;
        $this->deleteReplaced($existing, $uploaded);
        unset($this->children[$parentId]);
    }

    public function verifiesUpload(string $path, int $size, string $sha256): bool
    {
        $file = $this->uploaded[RemotePath::normalize($path)] ?? null;
        if ($file === null || $file['sha256Checksum'] === null) {
            return false;
        }
        if ((int) $file['size'] !== $size || $file['sha256Checksum'] !== $sha256) {
            throw new SyncError('unavailable', 'Remote upload verification failed');
        }
        return true;
    }

    public function copyToLocal(string $path, string $destination): bool
    {
        $file = $this->findFile($path);
        if ($file === null) {
            return false;
        }
        $this->drive->download($file['id'], $destination);
        return is_file($destination);
    }

    public function ensureDirectory(string $path): void
    {
        $this->ensureFolder($path);
    }

    public function deleteTrees(array $paths): void
    {
        $targets = [];
        foreach (array_unique(array_filter(array_map([RemotePath::class, 'normalize'], $paths))) as $path) {
            $id = $this->findFolderId($path) ?? $this->findFile($path)['id'] ?? null;
            if ($id !== null) {
                $targets[$path] = $id;
            }
        }
        $this->drive->deleteMany(array_values($targets));
        foreach (array_keys($targets) as $path) {
            $this->forget((string) $path);
        }
    }

    public function currentTimeMillis(): ?int
    {
        return $this->drive->serverTimeMillis;
    }

    private function ensureFolder(string $path): string
    {
        $path = RemotePath::normalize($path);
        if (isset($this->folders[$path])) {
            return $this->folders[$path];
        }
        $current = '';
        $parentId = DriveClient::APP_DATA_ROOT;
        foreach (explode('/', $path) as $segment) {
            $current = $current === '' ? $segment : "$current/$segment";
            if (isset($this->folders[$current])) {
                $parentId = $this->folders[$current];
                continue;
            }
            $existing = $this->findChild($parentId, $segment, true);
            if ($existing === null) {
                $existing = $this->drive->createFolder($parentId, $segment);
                unset($this->children[$parentId]);
            }
            $this->folders[$current] = $existing['id'];
            $parentId = $existing['id'];
        }
        return $parentId;
    }

    private function findFolderId(string $path): ?string
    {
        $path = RemotePath::normalize($path);
        if (isset($this->folders[$path])) {
            return $this->folders[$path];
        }
        $current = '';
        $parentId = DriveClient::APP_DATA_ROOT;
        foreach (explode('/', $path) as $segment) {
            $current = $current === '' ? $segment : "$current/$segment";
            $child = $this->findChild($parentId, $segment, true);
            if ($child === null) {
                return null;
            }
            $this->folders[$current] = $child['id'];
            $parentId = $child['id'];
        }
        return $parentId;
    }

    private function findFile(string $path): ?array
    {
        $path = RemotePath::normalize($path);
        if ($path === '') {
            return null;
        }
        $parentId = $this->findFolderId(RemotePath::parent($path));
        return $parentId === null ? null : $this->findChild($parentId, RemotePath::name($path), false);
    }

    /** @return list<array> */
    private function existingFiles(string $path, string $parentId): array
    {
        $name = RemotePath::name($path);
        return array_values(array_filter($this->childrenOf($parentId), static fn (array $c): bool => $c['name'] === $name && $c['mimeType'] !== DriveClient::FOLDER_MIME_TYPE));
    }

    private function deleteReplaced(array $existing, array $uploaded): void
    {
        $ids = array_values(array_filter(array_map(static fn (array $f): string => $f['id'], $existing), static fn (string $id): bool => $id !== $uploaded['id']));
        if ($ids !== []) {
            $this->drive->deleteMany($ids);
        }
    }

    private function findChild(string $parentId, string $name, bool $folder): ?array
    {
        $matches = array_values(array_filter($this->childrenOf($parentId), static fn (array $c): bool => $c['name'] === $name
            && ($folder ? $c['mimeType'] === DriveClient::FOLDER_MIME_TYPE : $c['mimeType'] !== DriveClient::FOLDER_MIME_TYPE)));
        usort($matches, static fn (array $a, array $b): int => strcmp((string) $b['modifiedTime'], (string) $a['modifiedTime']) ?: strcmp($a['id'], $b['id']));
        return $matches[0] ?? null;
    }

    /** @return list<array> */
    private function childrenOf(string $parentId): array
    {
        return $this->children[$parentId] ??= $this->drive->listChildren($parentId);
    }

    private function forget(string $path): void
    {
        $parent = $this->folders[RemotePath::parent($path)] ?? null;
        if ($parent !== null) {
            unset($this->children[$parent]);
        }
        foreach (array_keys($this->folders) as $known) {
            if ($known !== '' && ($known === $path || str_starts_with((string) $known, "$path/"))) {
                unset($this->children[$this->folders[$known]], $this->folders[$known]);
            }
        }
        foreach (array_keys($this->uploaded) as $known) {
            if ($known === $path || str_starts_with((string) $known, "$path/")) {
                unset($this->uploaded[$known]);
            }
        }
    }

    /** Only journal files with a version and checksum are cached (DriveJournalCache.kt). */
    private static function cacheKey(array $file): ?string
    {
        if (!(str_starts_with($file['name'], Journal::RECORD_PREFIX) || str_starts_with($file['name'], Journal::COMMIT_PREFIX))
            || $file['version'] === null || preg_match('/^\d+$/D', $file['version']) !== 1
            || $file['sha256Checksum'] === null || preg_match('/^[a-f0-9]{64}$/D', $file['sha256Checksum']) !== 1
            || $file['size'] === null || preg_match('/^\d+$/D', $file['size']) !== 1 || (int) $file['size'] > 32 * 1024 * 1024) {
            return null;
        }
        return hash('sha256', $file['id'] . "\n" . $file['version'] . "\n" . $file['sha256Checksum']);
    }
}

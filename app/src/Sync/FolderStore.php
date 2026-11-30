<?php

declare(strict_types=1);

namespace Foliore\Sync;

/**
 * A synced library in a local folder, laid out like Drive's app folder. Used
 * by the tests, and by the app's own engine in the interoperability test
 * (SyncDeletionTest.FolderStore is the same idea).
 */
final class FolderStore implements RemoteStore
{
    public ?int $clock = null;

    public function __construct(private readonly string $root, private readonly string $scope = 'folder:test')
    {
        if (!is_dir($root)) {
            mkdir($root, 0777, true);
        }
    }

    public function scope(): string
    {
        return $this->scope;
    }

    public function listRootEntries(): array
    {
        clearstatcache();
        $entries = [];
        foreach (scandir($this->root) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $this->root . '/' . $name;
            $entries[] = new RemoteEntry($name, is_dir($path), (int) (filemtime($path) * 1000));
        }
        return $entries;
    }

    public function readText(string $path): ?string
    {
        $file = $this->file($path);
        return is_file($file) ? (string) file_get_contents($file) : null;
    }

    public function readTexts(array $paths): array
    {
        $texts = [];
        foreach ($paths as $path) {
            $texts[$path] = $this->readText($path);
        }
        return $texts;
    }

    public function writeText(string $path, string $text, string $mimeType = 'application/json'): void
    {
        $file = $this->file($path);
        @mkdir(dirname($file), 0777, true);
        file_put_contents($file, $text);
    }

    public function replaceFile(string $path, string $source, string $mimeType): void
    {
        $file = $this->file($path);
        @mkdir(dirname($file), 0777, true);
        if (!copy($source, $file)) {
            throw new SyncError('failed', 'Cannot write ' . $path);
        }
    }

    public function verifiesUpload(string $path, int $size, string $sha256): bool
    {
        return false;
    }

    public function copyToLocal(string $path, string $destination): bool
    {
        $file = $this->file($path);
        return is_file($file) && copy($file, $destination);
    }

    public function ensureDirectory(string $path): void
    {
        $dir = $this->file($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
    }

    public function deleteTrees(array $paths): void
    {
        foreach ($paths as $path) {
            self::remove($this->file($path));
        }
    }

    public function currentTimeMillis(): ?int
    {
        return $this->clock ?? (int) (microtime(true) * 1000);
    }

    private function file(string $path): string
    {
        return $this->root . '/' . RemotePath::normalize($path);
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $name) {
                if ($name !== '.' && $name !== '..') {
                    self::remove($path . '/' . $name);
                }
            }
            @rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            @unlink($path);
        }
    }
}

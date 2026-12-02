<?php

declare(strict_types=1);

namespace Foliore\Update;

use Foliore\Paths;

/**
 * What fixing the installation took out of Foliore's folders, kept in
 * data/updates/quarantine/<id>/ (where visitors can't open it, and nothing in
 * it runs): item is the file or folder as it was, entry.json where it came
 * from. Nothing leaves the quarantine unless an administrator puts it back or
 * deletes it.
 */
final class Quarantine
{
    private const ID = '/^\d{8}-\d{6}-[a-f0-9]{6}$/';

    public function __construct(private readonly Installation $installation)
    {
    }

    public function dir(): string
    {
        return $this->installation->workDir() . '/quarantine';
    }

    /**
     * Moves a file or folder into the quarantine.
     *
     * @return array<string, mixed> its entry
     */
    public function put(string $path, string $kind, int $now): array
    {
        $id = gmdate('Ymd-His', $now) . '-' . bin2hex(random_bytes(3));
        $dir = $this->dir() . '/' . $id;
        if (!@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new UpdateError('update_cannot_write', 'Cannot create ' . $dir);
        }
        $folder = is_dir($path) && !is_link($path);
        $entry = [
            'id' => $id,
            'path' => $this->installation->relative($path) . ($folder ? '/' : ''),
            'origin' => $path,
            'kind' => $kind,
            'folder' => $folder,
            'size' => Tree::size($path),
            'movedAt' => $now,
        ];
        try {
            self::move($path, $dir . '/item');
            Paths::writeAtomic($dir . '/entry.json', json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } catch (\Throwable $error) {
            if (file_exists($dir . '/item') && !file_exists($path)) {
                self::move($dir . '/item', $path);
            }
            Tree::remove($dir);
            throw $error instanceof UpdateError ? $error : new UpdateError('update_cannot_write', $error->getMessage());
        }
        return $entry;
    }

    /** @return list<array<string, mixed>> newest first */
    public function list(): array
    {
        $list = [];
        foreach (Tree::entries($this->dir()) as $id) {
            $entry = $this->find($id);
            if ($entry !== null) {
                $list[] = $entry;
            }
        }
        usort($list, static fn (array $a, array $b): int => $b['movedAt'] <=> $a['movedAt'] ?: strcmp($b['id'], $a['id']));
        return $list;
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        if (preg_match(self::ID, $id) !== 1) {
            return null;
        }
        $json = @file_get_contents($this->dir() . '/' . $id . '/entry.json');
        $entry = $json === false ? null : json_decode($json, true);
        return is_array($entry) && ($entry['id'] ?? null) === $id && is_string($entry['origin'] ?? null) ? $entry : null;
    }

    /** Puts an item back where it was, if nothing took its place. */
    public function putBack(string $id): void
    {
        $entry = $this->find($id) ?? throw new UpdateError('quarantine_not_found', 'That item is no longer in quarantine.', [], 404);
        $origin = (string) $entry['origin'];
        if (!$this->allowed($origin)) {
            throw new UpdateError('quarantine_not_found', 'That item came from outside Foliore\'s folders.', [], 404);
        }
        if (file_exists($origin) || is_link($origin)) {
            throw new UpdateError('quarantine_taken', "Something else is already at {$entry['path']}.", ['path' => $entry['path']], 409);
        }
        if (!is_dir(dirname($origin)) && !@mkdir(dirname($origin), $this->installation->folderPermissions(), true)) {
            throw new UpdateError('update_cannot_write', 'Cannot create ' . dirname($origin));
        }
        self::move($this->dir() . '/' . $id . '/item', $origin);
        Tree::remove($this->dir() . '/' . $id);
    }

    public function delete(string $id): void
    {
        if ($this->find($id) === null) {
            throw new UpdateError('quarantine_not_found', 'That item is no longer in quarantine.', [], 404);
        }
        if (!Tree::remove($this->dir() . '/' . $id)) {
            throw new UpdateError('update_cannot_write', 'Part of it could not be deleted.');
        }
    }

    /**
     * Deletes every item in quarantine. Each one that could not go stays, and
     * says so after the others went.
     *
     * @return int how many were deleted
     */
    public function deleteAll(): int
    {
        $deleted = 0;
        $failed = [];
        foreach ($this->list() as $entry) {
            if (Tree::remove($this->dir() . '/' . $entry['id'])) {
                $deleted++;
            } else {
                $failed[] = (string) $entry['path'];
            }
        }
        if ($failed !== []) {
            throw new UpdateError('update_cannot_write', 'Could not delete: ' . implode(', ', $failed), ['paths' => $failed]);
        }
        return $deleted;
    }

    /** Only into Foliore's folder or its data folder. */
    private function allowed(string $path): bool
    {
        return Paths::isInside($path, $this->installation->root) || Paths::isInside($path, $this->installation->dataDir);
    }

    /** A rename; across disks, a copy and then the original removed. */
    private static function move(string $from, string $to): void
    {
        if (@rename($from, $to)) {
            return;
        }
        if (is_link($from)) {
            throw new UpdateError('update_cannot_write', "Cannot move $from");
        }
        Tree::copy($from, $to);
        if (!Tree::remove($from)) {
            throw new UpdateError('update_cannot_write', "Cannot remove $from after copying it");
        }
    }
}

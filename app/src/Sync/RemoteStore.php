<?php

declare(strict_types=1);

namespace Foliore\Sync;

/**
 * Where the synced library lives: the app's RemoteLibraryStore. Paths are
 * relative, "/"-separated and checked by Paths::remote(). Implementations:
 * DriveStore (Google Drive's hidden app folder) and FolderStore (a local
 * folder, for tests and for running the app's engine against the web's).
 */
interface RemoteStore
{
    /** A key that tells libraries apart, such as "drive:someone@example.com". */
    public function scope(): string;

    /** @return list<RemoteEntry> */
    public function listRootEntries(): array;

    public function readText(string $path): ?string;

    /**
     * Reads several root files at once (the journal reads hundreds).
     *
     * @param list<string> $paths
     * @return array<string, ?string>
     */
    public function readTexts(array $paths): array;

    public function writeText(string $path, string $text, string $mimeType = 'application/json'): void;

    /** Uploads a local file, replacing one with the same path. */
    public function replaceFile(string $path, string $source, string $mimeType): void;

    /** True when the provider confirmed the last upload's size and checksum; false asks for a read-back. */
    public function verifiesUpload(string $path, int $size, string $sha256): bool;

    /** Downloads a file; false when it does not exist. */
    public function copyToLocal(string $path, string $destination): bool;

    public function ensureDirectory(string $path): void;

    /** @param list<string> $paths files or folders */
    public function deleteTrees(array $paths): void;

    /** The provider's clock in milliseconds, or null when it is not known (collection then waits). */
    public function currentTimeMillis(): ?int;
}

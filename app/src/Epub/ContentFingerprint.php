<?php

declare(strict_types=1);

namespace Foliore\Epub;

/**
 * Identifies the readable content of an EPUB independently of its package
 * metadata, cover artwork, ZIP timestamps, compression and entry order. Same
 * algorithm as the app's EpubContentFingerprint.kt.
 */
final class ContentFingerprint
{
    public static function calculate(EpubArchive $archive, string $opfPath, ?string $coverPath, ?string $navPath, ?string $ncxPath): ?string
    {
        $ignored = array_values(array_filter([
            self::normalize($opfPath),
            $coverPath === null ? null : self::normalize($coverPath),
            $navPath === null ? null : self::normalize($navPath),
            $ncxPath === null ? null : self::normalize($ncxPath),
        ], static fn (?string $path): bool => $path !== null && $path !== ''));

        $names = [];
        foreach ($archive->listEntries() as $name) {
            if (!str_ends_with($name, '/') && !self::shouldIgnore($name, $ignored)) {
                $names[] = $name;
            }
        }
        if ($names === []) {
            return null;
        }
        sort($names, SORT_STRING);

        try {
            $budget = new ReadBudget(EpubArchive::EXPANDED_BYTES);
            $hash = hash_init('sha256');
            foreach ($names as $name) {
                hash_update($hash, pack('J', strlen($name)));
                hash_update($hash, $name);
                hash_update($hash, pack('J', (int) $archive->size($name)));
                $archive->stream($name, static function (string $chunk) use ($hash): void {
                    hash_update($hash, $chunk);
                }, $budget);
            }
            return hash_final($hash);
        } catch (EpubError) {
            return null;
        }
    }

    /** @param list<string> $ignored */
    private static function shouldIgnore(string $name, array $ignored): bool
    {
        $normalized = self::normalize($name);
        $lowercase = strtolower($normalized);
        if (in_array($normalized, $ignored, true)) {
            return true;
        }
        if ($lowercase === 'meta-inf/metadata.xml') {
            return true;
        }
        if (str_starts_with($lowercase, '__macosx/') || str_ends_with($lowercase, '/.ds_store')) {
            return true;
        }
        $dot = strrpos($lowercase, '.');
        $extension = $dot === false ? '' : substr($lowercase, $dot + 1);
        $isImage = in_array($extension, ['avif', 'bmp', 'gif', 'jpeg', 'jpg', 'png', 'svg', 'webp'], true);
        $isDocument = in_array($extension, ['htm', 'html', 'xhtml'], true);
        $slash = strrpos($lowercase, '/');
        $fileName = $slash === false ? $lowercase : substr($lowercase, $slash + 1);
        $fileDot = strrpos($fileName, '.');
        $fileName = $fileDot === false ? $fileName : substr($fileName, 0, $fileDot);
        $namedAsCover = $fileName === 'cover'
            || str_starts_with($fileName, 'cover-')
            || str_starts_with($fileName, 'cover_')
            || str_ends_with($fileName, '-cover')
            || str_ends_with($fileName, '_cover')
            || str_contains($fileName, 'coverpage')
            || str_contains($fileName, 'cover-page')
            || str_contains($fileName, 'cover_page');
        return ($isImage || $isDocument) && ($namedAsCover || str_contains($lowercase, '/cover/') || str_starts_with($lowercase, 'cover/'));
    }

    private static function normalize(string $path): string
    {
        return ltrim(trim($path), '/');
    }
}

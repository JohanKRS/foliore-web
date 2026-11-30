<?php

declare(strict_types=1);

namespace Foliore\Ai;

use Foliore\Security\LibraryKey;

/**
 * Covers found or drawn for a book, kept for a while so the person can look
 * at them and pick one (the app keeps them in its cache folder). Each one is
 * sealed with the library's public key in data/tmp/ai, like everything else
 * this server keeps, and goes away after a few hours.
 */
final class Candidates
{
    private const KEEP_FOR = 6 * 3600;
    private readonly string $dir;

    public function __construct(string $dataDir)
    {
        $this->dir = $dataDir . '/tmp/ai';
    }

    /**
     * Keeps an image for a book, with what is needed to use it later (found
     * or generated, and a generated one's prompt and style), and returns its id.
     */
    public function put(string $bookId, string $bytes, string $publicKey, array $meta = []): string
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0750, true) && !is_dir($this->dir)) {
            throw new \RuntimeException('Cannot create the folder for AI covers');
        }
        $this->purge();
        $id = bin2hex(random_bytes(16));
        $header = json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $sealed = sodium_crypto_box_seal($bookId . "\n" . $header . "\n" . $bytes, $publicKey);
        $path = $this->path($id);
        if (@file_put_contents($path, $sealed, LOCK_EX) !== strlen($sealed)) {
            @unlink($path);
            throw new \RuntimeException('Cannot keep the AI cover');
        }
        @chmod($path, 0600);
        return $id;
    }

    /**
     * The image kept for this book under this id, or null.
     *
     * @return array{bytes: string, meta: array}|null
     */
    public function get(string $id, string $bookId, LibraryKey $key): ?array
    {
        if (preg_match('/^[0-9a-f]{32}$/', $id) !== 1 || !is_file($this->path($id))) {
            return null;
        }
        $opened = sodium_crypto_box_seal_open((string) @file_get_contents($this->path($id)), $key->keypair());
        if (!is_string($opened) || !str_starts_with($opened, $bookId . "\n")) {
            return null;
        }
        $rest = substr($opened, strlen($bookId) + 1);
        $end = strpos($rest, "\n");
        $meta = $end === false ? null : json_decode(substr($rest, 0, $end), true);
        if (!is_array($meta)) {
            return null;
        }
        return ['bytes' => substr($rest, $end + 1), 'meta' => $meta];
    }

    /** Forgets what is older than a few hours. Uses the real clock, like file times (see TempFiles). */
    public function purge(): void
    {
        foreach (glob($this->dir . '/*.cover') ?: [] as $path) {
            if (is_file($path) && time() - (int) @filemtime($path) > self::KEEP_FOR) {
                @unlink($path);
            }
        }
    }

    private function path(string $id): string
    {
        return $this->dir . '/' . $id . '.cover';
    }
}

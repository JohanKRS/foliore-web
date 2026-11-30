<?php

declare(strict_types=1);

namespace Foliore\Storage;

/**
 * Short-lived files in data/tmp, inside the protected data folder rather than
 * the system temporary folder, which other accounts on a shared host may read.
 * Unencrypted book content only exists here while one request works on it.
 */
final class TempFiles
{
    private const STALE_AFTER = 6 * 3600;

    /** @var list<string> */
    private array $created = [];
    private readonly string $dir;

    public function __construct(string $dataDir)
    {
        $this->dir = $dataDir . '/tmp';
    }

    public function create(string $suffix = '.tmp'): string
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0750, true) && !is_dir($this->dir)) {
            throw new \RuntimeException('Cannot create the temporary folder');
        }
        $path = $this->dir . '/' . bin2hex(random_bytes(16)) . $suffix;
        if (@touch($path) === false) {
            throw new \RuntimeException('Cannot create a temporary file');
        }
        @chmod($path, 0600);
        $this->created[] = $path;
        return $path;
    }

    public function directory(): string
    {
        return $this->dir;
    }

    /** Deletes the files this object created. */
    public function cleanUp(): void
    {
        foreach ($this->created as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->created = [];
    }

    /** Deletes files a request left behind (a crash, a timeout). Uses the real clock, like file times. */
    public function purgeStale(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $path) {
            if (is_file($path) && time() - (int) @filemtime($path) > self::STALE_AFTER) {
                @unlink($path);
            }
        }
    }

    public function __destruct()
    {
        $this->cleanUp();
    }
}

<?php

declare(strict_types=1);

namespace Foliore;

/**
 * The scripts, styles and translations the page loads, each with a stamp
 * that changes whenever any of them changes. Hosts and CDNs often keep these
 * files for days whatever the headers say; a new stamp in their addresses
 * makes every browser load the new version right after an update.
 */
final class Assets
{
    private const TYPES = ['js', 'css', 'json', 'svg', 'woff2', 'wasm'];

    /** @var list<string>|null */
    private ?array $files = null;

    public function __construct(private readonly string $root)
    {
    }

    /** Paths under assets/, relative to the root, in a stable order. */
    public function files(): array
    {
        if ($this->files !== null) {
            return $this->files;
        }
        $files = [];
        $base = $this->root . '/assets';
        if (is_dir($base)) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                /** @var \SplFileInfo $file */
                if ($file->isFile() && in_array(strtolower($file->getExtension()), self::TYPES, true)) {
                    $files[] = 'assets/' . str_replace('\\', '/', substr($file->getPathname(), strlen($base) + 1));
                }
            }
        }
        sort($files, SORT_STRING);
        return $this->files = $files;
    }

    /** Changes when the version or any asset (its size or modification time) changes. */
    public function stamp(): string
    {
        $context = hash_init('sha256');
        hash_update($context, Version::VERSION . "\n");
        foreach ($this->files() as $path) {
            $stat = @stat($this->root . '/' . $path);
            hash_update($context, $path . ':' . ($stat === false ? '' : $stat['size'] . ':' . $stat['mtime']) . "\n");
        }
        return substr(hash_final($context), 0, 12);
    }

    /**
     * An import map that adds the stamp to every module, so the modules that
     * main.js imports are fetched again after an update too.
     *
     * @return array{imports: array<string, string>|\stdClass}
     */
    public function importMap(string $stamp): array
    {
        $imports = [];
        foreach ($this->files() as $path) {
            if (str_ends_with($path, '.js') || str_ends_with($path, '.mjs')) {
                $imports['./' . $path] = './' . $path . '?v=' . $stamp;
            }
        }
        return ['imports' => $imports === [] ? new \stdClass() : $imports];
    }
}

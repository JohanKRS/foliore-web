<?php

declare(strict_types=1);

namespace Foliore\Update;

/**
 * Puts a release's files in place: app/ and assets/ are renamed in whole (the
 * old ones renamed out), the other files are renamed over the old ones one by
 * one. Every rename is on one disk, so each takes an instant and a file is
 * never half written. What was there goes to the trash folder, and the log of
 * what moved lets a failure halfway put everything back.
 */
final class Swap
{
    /** @var list<array{0: string, 1: string}> renames done, as [from, to] */
    private array $log = [];

    public function __construct(private readonly string $root, private readonly string $trash)
    {
    }

    /**
     * @param string $source a folder laid out as foliore-web/
     * @param list<string> $folders folders of $source to put in whole
     * @param list<string> $files files of $source to put in, relative
     * @param list<string> $remove files to take out, relative
     */
    public function apply(string $source, array $folders, array $files, array $remove, int $folderMode): void
    {
        if (!is_dir($this->trash) && !@mkdir($this->trash, 0750, true)) {
            throw new UpdateError('update_cannot_write', 'Cannot create ' . $this->trash);
        }
        try {
            foreach ($folders as $folder) {
                $live = $this->root . '/' . $folder;
                if (file_exists($live)) {
                    $this->move($live, $this->trash . '/' . str_replace('/', '__', $folder));
                }
                $this->move($source . '/' . $folder, $live);
            }
            foreach ($files as $file) {
                $live = $this->root . '/' . $file;
                if (!is_dir(dirname($live)) && !@mkdir(dirname($live), $folderMode, true)) {
                    throw new UpdateError('update_cannot_write', 'Cannot create ' . dirname($live));
                }
                if (file_exists($live)) {
                    $this->move($live, $this->trash . '/' . str_replace('/', '__', $file));
                }
                $this->move($source . '/' . $file, $live);
            }
            foreach ($remove as $file) {
                $live = $this->root . '/' . $file;
                if (is_file($live)) {
                    $this->move($live, $this->trash . '/' . str_replace('/', '__', $file));
                }
            }
        } catch (\Throwable $error) {
            $this->undo();
            throw $error instanceof UpdateError ? $error : new UpdateError('update_cannot_write', $error->getMessage());
        }
        self::forgetCompiledCode();
    }

    /** Puts back what apply() moved, newest first. */
    public function undo(): void
    {
        foreach (array_reverse($this->log) as [$from, $to]) {
            @rename($to, $from);
        }
        $this->log = [];
        self::forgetCompiledCode();
    }

    /** PHP may keep compiled files in memory (OPcache): forget them so the next request reads the new ones. */
    public static function forgetCompiledCode(): void
    {
        clearstatcache(true);
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    private function move(string $from, string $to): void
    {
        if (!@rename($from, $to)) {
            throw new UpdateError('update_cannot_write', "Cannot move $from to $to");
        }
        $this->log[] = [$from, $to];
    }
}

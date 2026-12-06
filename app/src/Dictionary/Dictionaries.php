<?php

declare(strict_types=1);

namespace Foliore\Dictionary;

use Foliore\App;
use Foliore\Update\GitHub;
use Foliore\Update\UpdateError;

/**
 * The dictionaries of this server, in data/dictionaries/<id>/: the files of
 * one StarDict dictionary each (as KOReader reads them, so devices take
 * them as they are), its lookup indexes, and dictionary.json with what the
 * catalog said of it. They serve every account; administrators add and
 * remove them in Settings › Dictionaries.
 *
 * <id> is <language of the words>-<language of the definitions>, with
 * Wiktionary's language codes (pt-pt, fr-en, roa-gpm-pt).
 */
final class Dictionaries
{
    private const META = 'dictionary.json';
    /** Words longer than this are no word. */
    public const MAX_WORD = 100;
    /** Codes that Wiktionary writes otherwise than books do (BCP 47). */
    private const ALIASES = ['sr' => ['sh'], 'hr' => ['sh'], 'bs' => ['sh'], 'cnr' => ['sh'], 'nb' => ['no'], 'nn' => ['no'], 'no' => ['nb'],
        'fil' => ['tl'], 'tl' => ['fil'], 'iw' => ['he'], 'in' => ['id'], 'zh' => ['cmn'], 'cmn' => ['zh'], 'yue' => ['zh'], 'ckb' => ['ku'], 'kmr' => ['ku']];
    /** Leftovers of an interrupted download are deleted after this long. */
    private const LEFTOVER = 3600;
    /** The folder in the data folder. */
    public const FOLDER = 'dictionaries';

    public function __construct(public readonly string $dir)
    {
    }

    public static function of(App $app): self
    {
        return new self($app->config()->dataDir() . '/' . self::FOLDER);
    }

    /**
     * The dictionaries here, by id.
     *
     * @return array<string, array{id: string, words: string, definitions: string, name: string, entries: int, forms: int, bytes: int, sha256: string, date: string, installedAt: int}>
     */
    public function installed(): array
    {
        $found = [];
        foreach (@scandir($this->dir) ?: [] as $id) {
            if (preg_match(Catalog::ID, $id) !== 1) {
                continue;
            }
            $meta = json_decode((string) @file_get_contents("{$this->dir}/$id/" . self::META), true);
            if (is_array($meta) && ($meta['id'] ?? null) === $id) {
                $found[$id] = $meta;
            }
        }
        ksort($found);
        return $found;
    }

    public function has(string $id): bool
    {
        return preg_match(Catalog::ID, $id) === 1 && is_file("{$this->dir}/$id/" . self::META);
    }

    public function open(string $id): StarDict
    {
        if (!$this->has($id)) {
            throw new DictionaryError("There is no dictionary $id.", 'dictionary_not_found', 404);
        }
        return new StarDict("{$this->dir}/$id", $id);
    }

    /**
     * Downloads the catalog's dictionary $entry, checks it, and puts it in
     * place of the one with its id, if there was one.
     *
     * @param array{id: string, words: string, definitions: string, name: string, entries: int, forms: int, bytes: int, size: int, sha256: string, date: string} $entry
     */
    public function install(array $entry, GitHub $github, int $now): void
    {
        $id = $entry['id'];
        if (preg_match(Catalog::ID, $id) !== 1) {
            throw new DictionaryError("$id is no dictionary.", 'dictionary_not_found', 404);
        }
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0750, true) && !is_dir($this->dir)) {
            throw new DictionaryError("Cannot make {$this->dir}.", 'dictionary_cannot_write', 500);
        }
        $lock = @fopen("{$this->dir}/.lock", 'c');
        if ($lock === false) {
            throw new DictionaryError("Cannot write in {$this->dir}.", 'dictionary_cannot_write', 500);
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw new DictionaryError('Another dictionary is being added. Try again in a moment.', 'dictionary_busy');
        }
        $suffix = bin2hex(random_bytes(4));
        $download = "{$this->dir}/.download-$id-$suffix.zip";
        $new = "{$this->dir}/.new-$id-$suffix";
        try {
            $this->clearLeftovers();
            $free = @disk_free_space($this->dir);
            if (is_float($free) && $free < $entry['size'] + $entry['bytes'] + 32 * 1024 * 1024) {
                throw new DictionaryError('There is not enough space on the server for this dictionary.', 'dictionary_no_space', 507);
            }
            try {
                $status = $github->download(Catalog::url($id . '.zip'), $download, $entry['size'] + 1024, 900);
            } catch (UpdateError $error) {
                throw new DictionaryError($error->getMessage(), $error->errorCode === 'update_needs_curl' ? 'dictionary_needs_curl' : 'dictionaries_unreachable', 502);
            }
            if ($status !== 200) {
                throw new DictionaryError("GitHub answered $status for $id.zip.", 'dictionaries_unreachable', 502);
            }
            if (!hash_equals($entry['sha256'], (string) hash_file('sha256', $download))) {
                throw new DictionaryError("$id.zip is not the file the list describes.", 'dictionary_damaged', 502);
            }
            $this->unpack($download, $new, $id);
            $dictionary = new StarDict($new, $id);
            $dictionary->index();
            unset($dictionary);
            $meta = array_diff_key($entry, ['size' => 0]) + ['installedAt' => $now];
            if (@file_put_contents("$new/" . self::META, json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false) {
                throw new DictionaryError("Cannot write in $new.", 'dictionary_cannot_write', 500);
            }
            $target = "{$this->dir}/$id";
            $old = null;
            if (is_dir($target)) {
                $old = "{$this->dir}/.old-$id-$suffix";
                if (!@rename($target, $old)) {
                    throw new DictionaryError("Cannot replace $target.", 'dictionary_cannot_write', 500);
                }
            }
            if (!@rename($new, $target)) {
                if ($old !== null) {
                    @rename($old, $target);
                }
                throw new DictionaryError("Cannot write $target.", 'dictionary_cannot_write', 500);
            }
            if ($old !== null) {
                self::removeTree($old);
            }
        } finally {
            @unlink($download);
            if (is_dir($new)) {
                self::removeTree($new);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function remove(string $id): bool
    {
        if (!$this->has($id)) {
            return false;
        }
        $gone = "{$this->dir}/.old-$id-" . bin2hex(random_bytes(4));
        if (!@rename("{$this->dir}/$id", $gone)) {
            throw new DictionaryError("Cannot remove {$this->dir}/$id.", 'dictionary_cannot_write', 500);
        }
        self::removeTree($gone);
        return true;
    }

    /**
     * The files of dictionary $id as devices take them: the StarDict files and
     * its pictures, with their sizes (not the lookup indexes, which KOReader
     * makes its own way).
     *
     * @return list<array{name: string, size: int}>
     */
    public function files(string $id): array
    {
        if (!$this->has($id)) {
            return [];
        }
        $dir = "{$this->dir}/$id";
        $files = [];
        foreach (StarDict::files($dir, $id) as $name) {
            $files[] = ['name' => $name, 'size' => (int) filesize("$dir/$name")];
        }
        foreach (@scandir("$dir/res") ?: [] as $name) {
            if (self::resource($name) && is_file("$dir/res/$name")) {
                $files[] = ['name' => "res/$name", 'size' => (int) filesize("$dir/res/$name")];
            }
        }
        return $files;
    }

    /** The path of one of files($id), or null. */
    public function file(string $id, string $name): ?string
    {
        foreach ($this->files($id) as $file) {
            if ($file['name'] === $name) {
                return "{$this->dir}/$id/$name";
            }
        }
        return null;
    }

    /**
     * The languages of words (Wiktionary's codes) that may hold a word of a
     * book in $language (BCP 47, such as pt-BR), among $available.
     *
     * @param list<string> $available
     * @return list<string>
     */
    public static function wordsFor(?string $language, array $available): array
    {
        $base = strtolower(explode('-', str_replace('_', '-', trim((string) $language)))[0]);
        if ($base === '') {
            return [];
        }
        $found = [];
        foreach ([$base, ...(self::ALIASES[$base] ?? [])] as $code) {
            if (in_array($code, $available, true) && !in_array($code, $found, true)) {
                $found[] = $code;
            }
        }
        return $found;
    }

    /**
     * The definitions of $word: first in the dictionaries for the book's
     * $language, and in the others only when those have nothing. Each
     * dictionary that has the word gives its entries: those defined in the
     * book's own language first, then in the order of $definitions
     * (languages of definitions, the reader's first).
     *
     * @param list<string> $definitions
     * @return array{word: string, results: list<array{id: string, words: string, definitions: string, entries: list<array{word: string, html: string}>}>}
     */
    public function lookup(string $word, ?string $language, array $definitions, int $limit = 6): array
    {
        $word = self::clean($word);
        $installed = $this->installed();
        if ($word === '' || $installed === []) {
            return ['word' => $word, 'results' => []];
        }
        $available = array_values(array_unique(array_column($installed, 'words')));
        $preferred = self::wordsFor($language, $available);
        $own = self::wordsFor($language, array_values(array_unique(array_column($installed, 'definitions'))));
        $definitions = array_values(array_unique([...$own, ...$definitions]));
        $results = $this->search($word, array_filter($installed, static fn (array $meta): bool => in_array($meta['words'], $preferred, true)), $definitions, $limit);
        if ($results === []) {
            $results = $this->search($word, array_filter($installed, static fn (array $meta): bool => !in_array($meta['words'], $preferred, true)), $definitions, $limit);
        }
        return ['word' => $word, 'results' => $results];
    }

    /**
     * The word as the page sends it, without the punctuation around it.
     */
    public static function clean(string $word): string
    {
        $word = trim((string) preg_replace('/\s+/u', ' ', $word));
        $word = (string) preg_replace('/^[\p{P}\p{S}\s]+|[\p{P}\p{S}\s]+$/u', '', $word);
        return mb_strlen($word) > self::MAX_WORD ? '' : $word;
    }

    /**
     * @param array<string, array<string, mixed>> $dictionaries
     * @param list<string> $definitions
     * @return list<array{id: string, words: string, definitions: string, entries: list<array{word: string, html: string}>}>
     */
    private function search(string $word, array $dictionaries, array $definitions, int $limit): array
    {
        uasort($dictionaries, static function (array $a, array $b) use ($definitions): int {
            $rank = static fn (array $meta): int => ($at = array_search($meta['definitions'], $definitions, true)) === false ? PHP_INT_MAX : $at;
            return [$rank($a), $a['id']] <=> [$rank($b), $b['id']];
        });
        $results = [];
        foreach ($dictionaries as $id => $meta) {
            try {
                $dictionary = $this->open((string) $id);
                $found = [];
                foreach (self::variants($word) as $variant) {
                    $found = $dictionary->lookup($variant, $limit);
                    if ($found !== []) {
                        break;
                    }
                }
            } catch (DictionaryError $error) {
                error_log('[Foliore] Dictionary ' . $id . ': ' . $error->getMessage());
                continue;
            }
            if ($found === []) {
                continue;
            }
            $results[] = [
                'id' => (string) $id,
                'words' => (string) $meta['words'],
                'definitions' => (string) $meta['definitions'],
                'entries' => array_map(static fn (array $entry): array => [
                    'word' => $entry['word'],
                    'html' => DefinitionHtml::clean($entry['definition'], $entry['type']),
                ], $found),
            ];
        }
        return $results;
    }

    /**
     * The word, then what it may be without what is glued to it: an elided
     * article (l'homme, dell'arte), a possessive (Dickens's), a pronoun after a
     * hyphen (disse-me, dímelo is not split).
     *
     * @return list<string>
     */
    private static function variants(string $word): array
    {
        $straight = str_replace(['’', 'ʼ', '‘'], "'", $word);
        $variants = [$word, $straight];
        if (preg_match("/^[\\p{L}]{1,6}'(\\p{L}.*)$/u", $straight, $match) === 1) {
            $variants[] = $match[1];
        }
        if (preg_match("/^(.+?)'s?$/u", $straight, $match) === 1) {
            $variants[] = $match[1];
        }
        if (preg_match('/^(\p{L}+)-\p{L}/u', $straight, $match) === 1) {
            $variants[] = $match[1];
        }
        return array_values(array_unique($variants));
    }

    private function unpack(string $zipPath, string $into, string $id): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::RDONLY) !== true) {
            throw new DictionaryError("$id.zip cannot be opened.", 'dictionary_damaged', 502);
        }
        try {
            $names = [];
            $total = 0;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                if ($stat === false) {
                    throw new DictionaryError("$id.zip has an unreadable entry.", 'dictionary_damaged', 502);
                }
                $name = (string) $stat['name'];
                if (str_ends_with($name, '/')) {
                    continue;
                }
                if ($zip->getExternalAttributesIndex($index, $system, $attributes) && $system === \ZipArchive::OPSYS_UNIX
                    && (($attributes >> 16) & 0170000) === 0120000) {
                    throw new DictionaryError("$id.zip holds a link.", 'dictionary_damaged', 502);
                }
                $top = in_array($name, array_map(static fn (string $suffix): string => $id . $suffix, ['.ifo', '.idx', '.syn', '.dict', '.dict.dz', '.css']), true);
                if (!$top && !(str_starts_with($name, 'res/') && self::resource(substr($name, 4)))) {
                    continue; // not part of a dictionary
                }
                $total += (int) $stat['size'];
                if ($total > Catalog::MAX_DICTIONARY) {
                    throw new DictionaryError("$id.zip is too large.", 'dictionary_damaged', 502);
                }
                $names[] = $name;
            }
            if (!in_array("$id.ifo", $names, true) || !in_array("$id.idx", $names, true)
                || (!in_array("$id.dict", $names, true) && !in_array("$id.dict.dz", $names, true))) {
                throw new DictionaryError("$id.zip is not a whole dictionary.", 'dictionary_damaged', 502);
            }
            if (!@mkdir($into, 0750) || !$zip->extractTo($into, $names)) {
                throw new DictionaryError("$id.zip could not be unpacked.", 'dictionary_cannot_write', 500);
            }
        } finally {
            $zip->close();
        }
    }

    private static function resource(string $name): bool
    {
        return preg_match('/^[\w][\w.-]{0,150}$/', $name) === 1 && !str_contains($name, '..');
    }

    private function clearLeftovers(): void
    {
        $now = time(); // the files' own clock
        foreach (@scandir($this->dir) ?: [] as $name) {
            if (preg_match('/^\.(download|new|old)-/', $name) === 1 && $now - (int) @filemtime("{$this->dir}/$name") > self::LEFTOVER) {
                is_dir("{$this->dir}/$name") ? self::removeTree("{$this->dir}/$name") : @unlink("{$this->dir}/$name");
            }
        }
    }

    private static function removeTree(string $dir): void
    {
        foreach (@scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = "$dir/$name";
            is_dir($path) && !is_link($path) ? self::removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}

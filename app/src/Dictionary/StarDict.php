<?php

declare(strict_types=1);

namespace Foliore\Dictionary;

/**
 * A dictionary in the StarDict format, the one KOReader reads: <name>.ifo
 * (what it is), <name>.idx (the headwords, sorted, each with where its
 * definition lies), <name>.dict or .dict.dz (the definitions) and, if it has
 * one, <name>.syn (other forms, such as plurals and conjugations, each
 * pointing at a headword).
 *
 * To look words up without reading the whole index, index() writes beside
 * it where each entry of .idx and .syn starts (4 bytes per entry, in
 * <name>.idx.at and <name>.syn.at), and lookups search those by halves.
 */
final class StarDict
{
    /** Definitions longer than this are cut (a few pages of text at most). */
    private const MAX_DEFINITION = 262144;

    /** @var array<string, string> */
    public readonly array $info;
    private string $dir;
    private string $name;
    private int $offsetBits;
    /** @var resource|null */
    private $idx = null;
    /** @var resource|null */
    private $idxAt = null;
    /** @var resource|null */
    private $syn = null;
    /** @var resource|null */
    private $synAt = null;
    private int $idxCount = 0;
    private int $synCount = 0;
    private ?DictZip $zipped = null;
    /** @var resource|null */
    private $plain = null;

    public function __construct(string $dir, string $name)
    {
        $this->dir = rtrim($dir, '/\\');
        $this->name = $name;
        $ifo = @file_get_contents($this->path('.ifo'));
        if ($ifo === false || !str_starts_with(ltrim($ifo, "\xEF\xBB\xBF"), "StarDict's dict ifo file")) {
            throw new DictionaryError("$name.ifo is missing or is not a StarDict dictionary.");
        }
        $info = [];
        foreach (preg_split('/\r?\n/', $ifo) ?: [] as $line) {
            $at = strpos($line, '=');
            if ($at !== false) {
                $info[trim(substr($line, 0, $at))] = trim(substr($line, $at + 1));
            }
        }
        $this->info = $info;
        $this->offsetBits = ($info['idxoffsetbits'] ?? '32') === '64' ? 64 : 32;
        $type = $info['sametypesequence'] ?? '';
        if ($type !== '' && !in_array($type, ['h', 'm', 'g', 'x'], true)) {
            throw new DictionaryError("$name has definitions of a kind Foliore does not show ($type).");
        }
    }

    public function __destruct()
    {
        foreach ([$this->idx, $this->idxAt, $this->syn, $this->synAt, $this->plain] as $file) {
            if (is_resource($file)) {
                fclose($file);
            }
        }
    }

    /** The files that make the dictionary, as they are on disk (without the lookup indexes). */
    public static function files(string $dir, string $name): array
    {
        $found = [];
        foreach (['.ifo', '.idx', '.syn', '.dict', '.dict.dz', '.css'] as $suffix) {
            if (is_file("$dir/$name$suffix")) {
                $found[] = "$name$suffix";
            }
        }
        return $found;
    }

    /** Whether the lookup indexes are written and match the dictionary. */
    public function indexed(): bool
    {
        foreach (['.idx', '.syn'] as $part) {
            if (!is_file($this->path($part))) {
                continue;
            }
            $at = $this->path($part . '.at');
            if (!is_file($at) || filemtime($at) < filemtime($this->path($part))) {
                return false;
            }
        }
        return true;
    }

    /** Writes the lookup indexes (a pass over .idx and .syn). */
    public function index(): void
    {
        $this->writeStarts('.idx', $this->offsetBits === 64 ? 12 : 8);
        if (is_file($this->path('.syn'))) {
            $this->writeStarts('.syn', 4);
        }
    }

    /**
     * The entries for a word: the headwords written like it (letter case
     * aside), then those of which it is a form. Each is its headword and its
     * definition, as the dictionary has it.
     *
     * @return list<array{word: string, definition: string, type: string}>
     */
    public function lookup(string $word, int $limit = 6): array
    {
        $word = trim($word);
        if ($word === '' || strlen($word) > 256) {
            return [];
        }
        $this->open();
        $found = [];
        $seen = [];
        $add = function (int $entry) use (&$found, &$seen): void {
            if (!isset($seen[$entry])) {
                $seen[$entry] = true;
                $found[] = $entry;
            }
        };
        $folded = mb_strtolower($word, 'UTF-8');
        // Headwords: the same writing first, then the same letters in another case.
        $matches = $this->equal($this->idx, $this->idxAt, $this->idxCount, $word);
        foreach ($matches as [$entry, $text]) {
            if ($text === $word) {
                $add($entry);
            }
        }
        foreach ($matches as [$entry, $text]) {
            if (mb_strtolower($text, 'UTF-8') === $folded) {
                $add($entry);
            }
        }
        if ($folded !== $word) {
            foreach ($this->equal($this->idx, $this->idxAt, $this->idxCount, $folded) as [$entry, $text]) {
                if (mb_strtolower($text, 'UTF-8') === $folded) {
                    $add($entry);
                }
            }
        }
        // Forms of other headwords.
        if ($this->syn !== null) {
            foreach ([$word, $folded] as $form) {
                foreach ($this->equal($this->syn, $this->synAt, $this->synCount, $form) as [$position, $text]) {
                    if (mb_strtolower($text, 'UTF-8') === $folded) {
                        $add($this->synTarget($position));
                    }
                }
            }
        }
        $answer = [];
        foreach (array_slice($found, 0, $limit) as $entry) {
            [$headword, $offset, $size] = $this->entry($entry);
            $answer[] = ['word' => $headword, 'definition' => $this->definition($offset, $size), 'type' => $this->info['sametypesequence'] ?? 'h'];
        }
        return $answer;
    }

    private function path(string $suffix): string
    {
        return $this->dir . '/' . $this->name . $suffix;
    }

    private function open(): void
    {
        if ($this->idx !== null) {
            return;
        }
        if (!$this->indexed()) {
            $this->index();
        }
        $this->idx = $this->openFile('.idx');
        $this->idxAt = $this->openFile('.idx.at');
        $this->idxCount = intdiv((int) filesize($this->path('.idx.at')), 4);
        if (is_file($this->path('.syn'))) {
            $this->syn = $this->openFile('.syn');
            $this->synAt = $this->openFile('.syn.at');
            $this->synCount = intdiv((int) filesize($this->path('.syn.at')), 4);
        }
        if (is_file($this->path('.dict.dz'))) {
            $this->zipped = new DictZip($this->path('.dict.dz'));
        } elseif (is_file($this->path('.dict'))) {
            $this->plain = $this->openFile('.dict');
        } else {
            throw new DictionaryError("{$this->name} has no definitions file.");
        }
    }

    /** @return resource */
    private function openFile(string $suffix)
    {
        $file = @fopen($this->path($suffix), 'rb');
        if ($file === false) {
            throw new DictionaryError("Cannot open {$this->name}$suffix.");
        }
        return $file;
    }

    /** Writes where each entry starts: after its word, the entry has $tail bytes. */
    private function writeStarts(string $part, int $tail): void
    {
        $source = $this->path($part);
        $data = @file_get_contents($source);
        if ($data === false) {
            throw new DictionaryError("Cannot read {$this->name}$part.");
        }
        $temporary = $this->path($part . '.at.tmp');
        $out = @fopen($temporary, 'wb');
        if ($out === false) {
            throw new DictionaryError("Cannot write beside {$this->name}$part.");
        }
        $length = strlen($data);
        $buffer = '';
        for ($at = 0; $at < $length;) {
            $end = strpos($data, "\0", $at);
            if ($end === false || $end + 1 + $tail > $length) {
                break;
            }
            $buffer .= pack('N', $at);
            if (strlen($buffer) >= 65536) {
                fwrite($out, $buffer);
                $buffer = '';
            }
            $at = $end + 1 + $tail;
        }
        fwrite($out, $buffer);
        fclose($out);
        unset($data);
        if (!@rename($temporary, $this->path($part . '.at'))) {
            @unlink($temporary);
            throw new DictionaryError("Cannot write beside {$this->name}$part.");
        }
    }

    /**
     * The entries whose word equals $word as StarDict sorts them (ASCII
     * letters in either case), each as [position, word].
     *
     * @param resource $file
     * @param resource $starts
     * @return list<array{0: int, 1: string}>
     */
    private function equal($file, $starts, int $count, string $word): array
    {
        $key = self::fold($word);
        $low = 0;
        $high = $count;
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if (strcmp(self::fold($this->wordAt($file, $starts, $middle)), $key) < 0) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }
        $found = [];
        for ($i = $low; $i < $count && count($found) < 32; $i++) {
            $text = $this->wordAt($file, $starts, $i);
            if (self::fold($text) !== $key) {
                break;
            }
            $found[] = [$i, $text];
        }
        return $found;
    }

    /** StarDict's order: bytes, with ASCII letters as lower case (g_ascii_strcasecmp). */
    private static function fold(string $text): string
    {
        return strtr($text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    }

    /**
     * @param resource $file
     * @param resource $starts
     */
    private function wordAt($file, $starts, int $position): string
    {
        fseek($starts, $position * 4);
        $start = unpack('N', (string) fread($starts, 4))[1] ?? 0;
        fseek($file, $start);
        $chunk = (string) fread($file, 300);
        $end = strpos($chunk, "\0");
        return $end === false ? $chunk : substr($chunk, 0, $end);
    }

    /** @return array{0: string, 1: int, 2: int} */
    private function entry(int $position): array
    {
        assert($this->idx !== null && $this->idxAt !== null);
        $word = $this->wordAt($this->idx, $this->idxAt, $position);
        fseek($this->idxAt, $position * 4);
        $start = unpack('N', (string) fread($this->idxAt, 4))[1] ?? 0;
        fseek($this->idx, $start + strlen($word) + 1);
        if ($this->offsetBits === 64) {
            $values = unpack('Jat/Nsize', (string) fread($this->idx, 12));
        } else {
            $values = unpack('Nat/Nsize', (string) fread($this->idx, 8));
        }
        return [$word, (int) ($values['at'] ?? 0), (int) ($values['size'] ?? 0)];
    }

    private function synTarget(int $position): int
    {
        assert($this->syn !== null && $this->synAt !== null);
        $word = $this->wordAt($this->syn, $this->synAt, $position);
        fseek($this->synAt, $position * 4);
        $start = unpack('N', (string) fread($this->synAt, 4))[1] ?? 0;
        fseek($this->syn, $start + strlen($word) + 1);
        return (int) (unpack('N', (string) fread($this->syn, 4))[1] ?? 0);
    }

    private function definition(int $offset, int $size): string
    {
        $size = min($size, self::MAX_DEFINITION);
        if ($this->zipped !== null) {
            $data = $this->zipped->read($offset, $size);
        } else {
            assert($this->plain !== null);
            fseek($this->plain, $offset);
            $data = (string) fread($this->plain, $size);
        }
        // Without sametypesequence, each definition starts with its type letter.
        if (($this->info['sametypesequence'] ?? '') === '' && $data !== '') {
            $data = substr($data, 1);
        }
        return rtrim($data, "\0");
    }
}

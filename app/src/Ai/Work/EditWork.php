<?php

declare(strict_types=1);

namespace Foliore\Ai\Work;

use Foliore\Http\HttpError;

/**
 * Books edited with the AI (the page's EditDialog): their details and their
 * covers, in one conversation. The details are filled in as a batch's
 * (BatchWork), the covers drawn as one book's versions (CoversWork) or as a
 * series' sets (SeriesWork); each part keeps its own work and entries, and
 * the conversation shows them in the order they came. A book is searched
 * for on the web once: the research its details came with is the covers',
 * and the covers' goes with the details.
 */
final class EditWork extends Work
{
    /** What the person edits: the details, or the covers. */
    public const PARTS = ['data', 'covers'];

    public function fresh(array $data): array
    {
        return self::base() + [
            'bookIds' => $data['bookIds'],
            'language' => $data['uiLanguage'] ?? 'en',
            // Started over by the person: the books are researched again, not taken from what was kept.
            'again' => ($data['anew'] ?? false) === true,
            'briefs' => [],
            'at' => 0,
            'data' => (new BatchWork())->fresh($data),
            // The covers start with the first ones asked for, which bring the books' details.
            'covers' => null,
        ];
    }

    public function act(array $state, string $action, array $data): array
    {
        $state['language'] = $data['uiLanguage'] ?? $state['language'];
        $part = $data['part'] ?? null;
        if ($action === 'stop' && $part === null) {
            return $this->stop($state);
        }
        if (!in_array($part, self::PARTS, true)) {
            throw new HttpError(400, 'invalid_field', 'part must say what is edited: data or covers.', ['field' => 'part']);
        }
        if ($part === 'covers' && $state['covers'] === null) {
            if ($action === 'stop') {
                return $this->settle($state);
            }
            if ($action !== 'generate') {
                throw new HttpError(409, 'ai_no_conversation', 'The conversation about the covers starts with the first covers.');
            }
            $state['covers'] = $this->part($state, 'covers')->fresh(['bookIds' => $this->order($state, $data), 'anew' => $state['again']] + $data);
        }
        $state[$part] = $this->part($state, $part)->act($state[$part], $action, $data);
        return $this->settle($state);
    }

    /**
     * Takes the next item of either part: the part doing less goes first, so
     * the details and the covers go on side by side.
     */
    public function claim(array $state, string $runner): array
    {
        $parts = array_values(array_filter(self::PARTS, static fn (string $part): bool => $state[$part] !== null));
        usort($parts, static fn (string $a, string $b): int => self::busyIn($state[$a]) <=> self::busyIn($state[$b]));
        foreach ($parts as $part) {
            [$state[$part], $item] = $this->part($state, $part)->claim($state[$part], $runner);
            if ($item !== null) {
                return [$this->settle($state), ['id' => $part . ':' . $item['id'], 'part' => $part, 'sub' => $item['id']] + $item];
            }
        }
        return [$this->settle($state), null];
    }

    public function wanted(array $state): int
    {
        $wanted = 0;
        foreach (self::PARTS as $part) {
            $wanted += $state[$part] === null ? 0 : $this->part($state, $part)->wanted($state[$part]);
        }
        return min(self::RUNNERS, $wanted);
    }

    /**
     * Does an item of a part. The research for a cover is what the book's
     * details came with, when they did; the details are asked for with the
     * research known, or bring it.
     */
    public function execute(array $item, array $state, callable $ask): array
    {
        $part = $item['part'];
        $book = $this->bookOf($state, $part, $item);
        if ($part === 'covers' && $item['type'] === 'research' && isset($state['briefs'][$book])) {
            return ['brief' => $state['briefs'][$book], 'summary' => null];
        }
        if ($part === 'data' && $item['type'] === 'fill') {
            $known = $state['briefs'][$book] ?? null;
            $research = ['research' => true] + ($known === null ? [] : ['briefs' => [$book => $known]]) + ($state['again'] && $known === null ? ['again' => true] : []);
            $ask = static fn (string $route, array $body): array => $ask($route, $route === 'ai/metadata-batch' ? $body + $research : $body);
        }
        return $this->part($state, $part)->execute(['id' => $item['sub']] + $item, $state[$part], $ask);
    }

    /** An item of a part is done: the research it brought is kept for the other part, and a failure every request would meet stops both. */
    public function finish(array $state, string $id, ?array $result, ?array $failure, ?string $runner = null): array
    {
        [$part, $sub] = explode(':', $id, 2) + [1 => ''];
        if (!in_array($part, self::PARTS, true) || $state[$part] === null) {
            return $state;
        }
        $item = null;
        foreach ($state[$part]['work'] as $one) {
            if ($one['id'] === $sub) {
                $item = $one;
            }
        }
        if ($item === null || $runner !== null && ($item['state'] !== 'running' || $item['runner'] !== $runner)) {
            return $state;
        }
        $brief = match (true) {
            $failure !== null => null,
            $part === 'data' && $item['type'] === 'fill' => $result['entry']['brief'] ?? null,
            $part === 'covers' && $item['type'] === 'research' => $result['brief'] ?? null,
            default => null,
        };
        $book = $this->bookOf($state, $part, $item);
        if (is_string($brief) && trim($brief) !== '' && is_string($book)) {
            $state['briefs'][$book] = $brief;
        }
        $state[$part] = $this->part($state, $part)->finish($state[$part], $sub, $result, $failure, $runner);
        if ($failure !== null && in_array($failure['code'], self::FINAL, true)) {
            foreach (self::PARTS as $other) {
                if ($other !== $part && $state[$other] !== null && self::working($state[$other])) {
                    $state[$other] = $this->part($state, $other)->stop($state[$other]);
                }
            }
        }
        return $this->settle($state);
    }

    public function stop(array $state): array
    {
        foreach (self::PARTS as $part) {
            if ($state[$part] !== null) {
                $state[$part] = $this->part($state, $part)->stop($state[$part]);
            }
        }
        return $this->settle($state);
    }

    public function release(array $state, array $live): array
    {
        foreach (self::PARTS as $part) {
            if ($state[$part] !== null) {
                $state[$part] = $this->part($state, $part)->release($state[$part], $live);
            }
        }
        return $this->settle($state);
    }

    /** Each part settled, the new entries of either given their place in the conversation, and the conversation's columns. */
    public function settle(array $state): array
    {
        $working = false;
        foreach (self::PARTS as $part) {
            if ($state[$part] === null) {
                continue;
            }
            $state[$part] = $this->part($state, $part)->settle($state[$part]);
            $working = $working || $state[$part]['meta']['status'] === 'working';
            foreach ($state[$part]['chat']['log'] ?? [] as $index => $entry) {
                if (!isset($entry['at'])) {
                    $state[$part]['chat']['log'][$index]['at'] = ++$state['at'];
                }
            }
        }
        $state['work'] = [];
        $progress = $working ? $this->progress($state) : [];
        // Planning and redrawing can finish without adding a chat entry. Keep the
        // last part that was actually working, even after progress clears.
        if ($working) {
            $state['lastPart'] = $progress['part'];
        }
        $state['meta'] = ['status' => $working ? 'working' : 'idle', 'progress' => $progress, 'summary' => $this->summary($state)];
        return $state;
    }

    public function markApplied(array $state, array $data): array
    {
        $part = $data['part'] ?? null;
        if (!in_array($part, self::PARTS, true) || $state[$part] === null) {
            throw new HttpError(400, 'invalid_field', 'part must say what was applied: data or covers.', ['field' => 'part']);
        }
        $state[$part] = $this->part($state, $part)->markApplied($state[$part], $data);
        return $this->settle($state);
    }

    public function view(array $state): array
    {
        return [
            'bookIds' => $state['bookIds'],
            'part' => $state['meta']['progress']['part'] ?? $state['meta']['summary']['part'] ?? $this->summary($state)['part'],
            'data' => (new BatchWork())->view($state['data']),
            'covers' => $state['covers'] === null ? null : $this->part($state, 'covers')->view($state['covers']),
        ];
    }

    /** What drew one cover of a series' set (SeriesWork::promptOf). */
    public function promptOf(array $state, string $set, string $book): ?array
    {
        return count($state['bookIds']) > 1 && $state['covers'] !== null ? (new SeriesWork())->promptOf($state['covers'], $set, $book) : null;
    }

    /** What drew one cover version of a single book (CoversWork::promptOf). */
    public function promptOfOption(array $state, string $option): ?array
    {
        return count($state['bookIds']) === 1 && $state['covers'] !== null ? (new CoversWork())->promptOf($state['covers'], $option) : null;
    }

    /** Art-direction source of one drawn cover/set in an Edit conversation, for distilling a reusable preset. */
    public function presetSourceOf(array $state, ?string $option, ?string $set, ?string $book): ?array
    {
        if ($state['covers'] === null) {
            return null;
        }
        if (count($state['bookIds']) === 1 && is_string($option) && $option !== '') {
            return (new CoversWork())->presetSourceOf($state['covers'], $option);
        }
        if (count($state['bookIds']) > 1 && is_string($set) && $set !== '') {
            return (new SeriesWork())->presetSourceOf($state['covers'], $set, $book);
        }
        return null;
    }

    protected function applied(array $state, array $item, ?array $result, ?array $failure): array
    {
        // Every item is a part's, and finished there.
        return $state;
    }

    protected function busy(array $state): mixed
    {
        return null;
    }

    /** What the parts at work are doing: the covers first, which take longer. */
    protected function progress(array $state): array
    {
        foreach (['covers', 'data'] as $part) {
            if (($state[$part]['meta']['status'] ?? null) === 'working') {
                return ['part' => $part] + $state[$part]['meta']['progress'];
            }
        }
        return [];
    }

    /** Older counts already identify the part. Only ambiguous rows need the full conversation read again. */
    public function outdated(array $summary): bool
    {
        return !isset($summary['part']) && !isset($summary['drawn']) && !isset($summary['sets']) && !isset($summary['filled']);
    }

    /** The last activity, with the covers drawn for the list. Older conversations have just the ordered log. */
    protected function summary(array $state): array
    {
        $last = null;
        $at = -1;
        $failed = false;
        foreach (self::PARTS as $part) {
            if ($state[$part] === null) {
                continue;
            }
            $failed = $failed || ($state[$part]['meta']['summary']['failed'] ?? false);
            $log = $state[$part]['chat']['log'] ?? [];
            $entry = $log === [] ? null : end($log);
            if ($entry !== null && ($entry['at'] ?? 0) > $at) {
                $at = $entry['at'] ?? 0;
                $last = $part;
            }
        }
        $last = $state['lastPart'] ?? $state['meta']['progress']['part'] ?? $last ?? ($state['covers'] === null ? 'data' : 'covers');
        $said = array_diff_key($state[$last]['meta']['summary'] ?? [], ['covers' => true, 'failed' => true, 'v' => true]);
        $covers = $state['covers']['meta']['summary']['covers'] ?? [];
        return ['part' => $last] + $said + ($covers === [] ? [] : ['covers' => $covers]) + ['failed' => $failed];
    }

    private function part(array $state, string $part): Work
    {
        return match ($part) {
            'data' => new BatchWork(),
            default => count($state['bookIds']) === 1 ? new CoversWork() : new SeriesWork(),
        };
    }

    /** The book an item is about, when it is about one. */
    private function bookOf(array $state, string $part, array $item): ?string
    {
        if ($part === 'covers' && count($state['bookIds']) === 1) {
            return $state['bookIds'][0];
        }
        return is_string($item['book'] ?? null) ? $item['book'] : null;
    }

    /**
     * The books in the page's order for the covers (the first is every set's
     * model): as it sent their details.
     *
     * @return list<string>
     */
    private function order(array $state, array $data): array
    {
        $order = [];
        foreach (is_array($data['books'] ?? null) ? $data['books'] : [] as $book) {
            $id = is_array($book) ? ($book['id'] ?? null) : null;
            if (is_string($id) && in_array($id, $state['bookIds'], true) && !in_array($id, $order, true)) {
                $order[] = $id;
            }
        }
        return [...$order, ...array_values(array_diff($state['bookIds'], $order))];
    }

    /** How many items a part has under way. */
    private static function busyIn(array $state): int
    {
        return count(array_filter($state['work'], static fn (array $item): bool => $item['state'] === 'running'));
    }
}

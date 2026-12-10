<?php

declare(strict_types=1);

namespace Foliore\Ai\Work;

use Foliore\Ai\CoverDesign;
use Foliore\Ai\ImageSizes;
use Foliore\Http\HttpError;

/**
 * The work of a conversation with the AI, which runs on the server: what the
 * person asks for becomes items of work (research a book, choose themes,
 * draw a cover, answer a message), each after the ones it needs; processes
 * of their own take them one by one (Api\AiConversationController) and put
 * what comes back into the conversation, as the page used to do. Each kind
 * of conversation says what its items are, how to do them and what the page
 * shows of it.
 *
 * Stopping is a new run: what was waiting is not done, what is under way
 * ends, and of that only what was paid for and is worth showing (a cover)
 * is kept. A failure every request would meet stops everything.
 */
abstract class Work
{
    /** Failures every request would meet: they stop all the work (the page's FINAL_FAILURES). */
    public const FINAL = ['ai_not_configured', 'ai_openai_needed', 'ai_key_rejected', 'ai_quota',
        'ai_anthropic_key_rejected', 'ai_anthropic_quota', 'ai_gemini_key_rejected', 'ai_gemini_quota', 'ai_needs_curl', 'not_signed_in'];
    /** Google's search suggestions an entry shows, at most (its terms: up to five with an answer). */
    private const MAX_SEARCH = 5;
    /** Processes that work on one conversation at the same time at most. */
    public const RUNNERS = 2;
    /** What an item that was not done says: stopped, or what it needed failed. */
    public const STOPPED = 'stopped';
    public const UNMET = 'unmet';
    /** Items of these types run this many at a time; one at a time of any other. */
    protected const AT_ONCE = ['draw' => 2, 'research' => 2, 'plan' => 2, 'fill' => 2];
    /**
     * Items of these types are taken before the others that can be done:
     * the short steps of covers asked for while others are drawn (a queue),
     * so the next ones start as soon as a process is free.
     */
    protected const FIRST = [];
    /** The longest message, and the images that go with one. */
    public const MAX_TEXT = 4000;
    /** A pasted image as the page shows it in the conversation: a small JPEG. */
    private const MAX_SHOWN = 60_000;
    /**
     * The version of what summary() gives, past the first kept as v: a
     * conversation listed with an older one has its summary made again.
     */
    protected const SUMMARY = 1;

    public static function for(string $kind): self
    {
        return match ($kind) {
            'covers' => new CoversWork(),
            'series-covers' => new SeriesWork(),
            'metadata' => new MetadataWork(),
            'batch' => new BatchWork(),
            'reader' => new ReaderWork(),
            'edit' => new EditWork(),
            'library' => new LibraryWork(),
            default => throw new HttpError(400, 'invalid_field', 'Unknown kind of conversation.', ['field' => 'kind']),
        };
    }

    /**
     * The state of a new conversation.
     *
     * @param array<string, mixed> $data what the controller checked of the request: the books, the language, the prompt
     */
    abstract public function fresh(array $data): array;

    /** What the person did in the conversation: asked for something, wrote, stopped. */
    abstract public function act(array $state, string $action, array $data): array;

    /**
     * Does one item: asks the AI through $ask (a route and what the page would
     * send it), and answers what came back.
     *
     * @param callable(string, array): array $ask
     */
    abstract public function execute(array $item, array $state, callable $ask): array;

    /** Puts what an item brought, or why it failed, into the conversation. */
    abstract protected function applied(array $state, array $item, ?array $result, ?array $failure): array;

    /** What the page shows of the conversation. */
    abstract public function view(array $state): array;

    /**
     * What the person applied from the conversation (a cover used, a preview
     * saved), kept with it: the page then shows it as applied and does not
     * offer it again until the AI brings something new.
     */
    public function markApplied(array $state, array $data): array
    {
        throw new HttpError(400, 'invalid_field', 'Unknown action.', ['field' => 'action']);
    }

    /** What the page shows as under way, as it used to keep it (busy, running…); null when nothing is. */
    abstract protected function busy(array $state): mixed;

    /** How far the work has come, for the header: what it is doing, and how many of how many. */
    abstract protected function progress(array $state): array;

    /** The last thing said in the conversation, for the list: who said it, and its words. */
    abstract protected function summary(array $state): array;

    /** What every conversation's state starts with: no work, the first run. */
    protected static function base(): array
    {
        return ['work' => [], 'run' => 0, 'items' => 0];
    }

    /**
     * Adds an item, to be done after the items named in $after.
     *
     * @param list<string> $after
     */
    protected function add(array &$state, array $item, array $after = []): string
    {
        $id = 'w' . ++$state['items'];
        $state['work'][] = $item + ['id' => $id, 'state' => 'pending', 'run' => $state['run'], 'after' => $after, 'runner' => null];
        return $id;
    }

    /**
     * The next item that can be done now, marked as taken by $runner. An item
     * whose need failed fails as well.
     *
     * @return array{0: array, 1: ?array} the state, and the item taken
     */
    public function claim(array $state, string $runner): array
    {
        for ($changed = true; $changed;) {
            $changed = false;
            foreach ($this->order($state) as $index) {
                $item = $state['work'][$index];
                if ($item['state'] !== 'pending') {
                    continue;
                }
                $need = $this->need($state, $item);
                if ($need === 'failed') {
                    $state = $this->finish($state, $item['id'], null, ['code' => self::UNMET]);
                    $changed = true;
                    break;
                }
                if ($need === 'waiting' || $this->running($state, $item['type']) >= (static::AT_ONCE[$item['type']] ?? 1)) {
                    continue;
                }
                $state['work'][$index]['state'] = 'running';
                $state['work'][$index]['runner'] = $runner;
                return [$this->settle($state), $state['work'][$index]];
            }
        }
        return [$this->settle($state), null];
    }

    /** @return list<int> the items in the order they are taken: those of the types in FIRST, then the others, each as they came. */
    private function order(array $state): array
    {
        $first = [];
        $then = [];
        foreach ($state['work'] as $index => $item) {
            if (in_array($item['type'], static::FIRST, true)) {
                $first[] = $index;
            } else {
                $then[] = $index;
            }
        }
        return [...$first, ...$then];
    }

    /** How many items could be done now, with the ones under way: how many processes the work can use. */
    public function wanted(array $state): int
    {
        $running = 0;
        $ready = [];
        foreach ($state['work'] as $item) {
            if ($item['state'] === 'running') {
                $running++;
            } elseif ($item['state'] === 'pending' && $this->need($state, $item) !== 'waiting') {
                $ready[$item['type']] = ($ready[$item['type']] ?? 0) + 1;
            }
        }
        foreach ($ready as $type => $count) {
            $running += min($count, max(0, (static::AT_ONCE[$type] ?? 1) - $this->running($state, $type)));
        }
        return min(self::RUNNERS, $running);
    }

    /** Whether there is work left: waiting or under way. */
    public static function working(array $state): bool
    {
        foreach ($state['work'] as $item) {
            if ($item['state'] === 'pending' || $item['state'] === 'running') {
                return true;
            }
        }
        return false;
    }

    /**
     * An item is done, or failed: what it brought goes into the conversation.
     * With $runner, only while that process still has it: an item given back
     * to be done again by another is that one's.
     */
    public function finish(array $state, string $id, ?array $result, ?array $failure, ?string $runner = null): array
    {
        $item = null;
        foreach ($state['work'] as $index => $one) {
            if ($one['id'] === $id) {
                if ($runner !== null && ($one['state'] !== 'running' || $one['runner'] !== $runner)) {
                    return $state;
                }
                $state['work'][$index]['state'] = $failure === null ? 'done' : 'failed';
                $item = $state['work'][$index];
                break;
            }
        }
        if ($item === null) {
            return $state;
        }
        $state = $this->applied($state, $item, $result, $failure);
        // A failure every request would meet: nothing more is tried.
        if ($failure !== null && in_array($failure['code'], self::FINAL, true) && $item['run'] === $state['run']) {
            $state = $this->cancel($state);
        }
        return $this->settle($state);
    }

    /** Stops what is going on: a new run, in which nothing waiting is done. */
    public function stop(array $state): array
    {
        $state['run']++;
        return $this->settle($this->cancel($state));
    }

    /**
     * Items taken by processes the server stopped go back to waiting, to be
     * taken again.
     *
     * @param list<string> $live the processes still at work
     */
    public function release(array $state, array $live): array
    {
        foreach ($state['work'] as $index => $item) {
            if ($item['state'] === 'running' && !in_array($item['runner'], $live, true)) {
                $state['work'][$index]['state'] = 'pending';
                $state['work'][$index]['runner'] = null;
            }
        }
        return $this->settle($state);
    }

    /**
     * What the readable columns say of the conversation (Conversations::meta),
     * and the work forgotten once all of it is done.
     */
    public function settle(array $state): array
    {
        $working = self::working($state);
        if (!$working) {
            $state['work'] = [];
        }
        $summary = $this->summary($state);
        $state['meta'] = ['status' => $working ? 'working' : 'idle', 'progress' => $working ? $this->progress($state) : [],
            'summary' => static::SUMMARY > 1 ? $summary + ['v' => static::SUMMARY] : $summary];
        return $state;
    }

    /** Whether a summary, as the list has it, was made before what summary() gives now. */
    public function outdated(array $summary): bool
    {
        return ($summary['v'] ?? 1) < static::SUMMARY;
    }

    /** Every waiting item of the run is not done. */
    private function cancel(array $state): array
    {
        foreach ($state['work'] as $item) {
            if ($item['state'] === 'pending') {
                $state = $this->finish($state, $item['id'], null, ['code' => self::STOPPED]);
            }
        }
        return $state;
    }

    /** Whether what the item needs is done ('ready'), still to come ('waiting'), or failed ('failed'). */
    private function need(array $state, array $item): string
    {
        $need = 'ready';
        foreach ($item['after'] as $id) {
            foreach ($state['work'] as $other) {
                if ($other['id'] !== $id) {
                    continue;
                }
                if ($other['state'] === 'failed') {
                    return 'failed';
                }
                if ($other['state'] !== 'done') {
                    $need = 'waiting';
                }
            }
        }
        return $need;
    }

    private function running(array $state, string $type): int
    {
        // Work of a run that was stopped ends on its own and holds nothing back.
        return count(array_filter($state['work'], static fn (array $item): bool => $item['state'] === 'running' && $item['type'] === $type && $item['run'] === $state['run']));
    }

    /** The items of a type that are waiting or under way in the current run. */
    protected static function active(array $state, ?string $type = null): array
    {
        return array_values(array_filter($state['work'], static fn (array $item): bool => ($item['state'] === 'pending' || $item['state'] === 'running')
            && $item['run'] === $state['run'] && ($type === null || $item['type'] === $type)));
    }

    /**
     * What $work answers, or $otherwise when it fails as one request may:
     * work that can go on without it (the research, the themes) goes on.
     */
    protected static function lenient(callable $work, array $otherwise): array
    {
        try {
            return $work();
        } catch (HttpError $error) {
            if (in_array($error->errorCode, self::FINAL, true)) {
                throw $error;
            }
            return $otherwise;
        }
    }

    /** Whether a failure is one the page shows: not a stop, and not what follows another failure. */
    protected static function shown(?array $failure): bool
    {
        return $failure !== null && !in_array($failure['code'], [self::STOPPED, self::UNMET], true);
    }

    /** A failure as the page shows it (an ApiError's code, status and details). */
    public static function failure(\Throwable $error): array
    {
        if ($error instanceof HttpError) {
            return ['code' => $error->errorCode, 'status' => $error->status, 'message' => $error->getMessage(), 'details' => $error->details];
        }
        error_log('[Foliore] AI conversation: ' . $error);
        return ['code' => 'server_error', 'status' => 500, 'message' => 'Unexpected server error. The details are in the PHP error log.', 'details' => []];
    }

    // What the page sends, checked.

    /** The style tags, notes and pasted images of a request. */
    protected static function style(array $data): array
    {
        $tags = [];
        foreach (is_array($data['tags'] ?? null) ? $data['tags'] : [] as $tag) {
            if (is_string($tag) && isset(CoverDesign::TAGS[$tag]) && !in_array($tag, $tags, true)) {
                $tags[] = $tag;
            }
        }
        $notes = is_string($data['notes'] ?? null) ? trim(mb_substr($data['notes'], 0, CoverDesign::MAX_NOTES)) : '';
        $images = self::ids($data['images'] ?? null, CoverDesign::MAX_PASTED);
        // The proportions go with the style, so a cover drawn again from the conversation keeps them; so does the resolution of covers redrawn from the books' own.
        return ['tags' => $tags, 'notes' => $notes === '' ? null : $notes, 'images' => $images === [] ? null : $images, 'ratio' => CoverDesign::ratio($data['ratio'] ?? null),
            'scale' => ImageSizes::scale($data['scale'] ?? null)];
    }

    /** @return list<string> */
    protected static function ids(mixed $ids, int $max): array
    {
        $list = [];
        foreach (is_array($ids) ? $ids : [] as $id) {
            if (is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) === 1 && !in_array($id, $list, true)) {
                $list[] = $id;
            }
        }
        return array_slice($list, 0, $max);
    }

    protected static function count(mixed $count, int $max): int
    {
        return is_int($count) ? max(1, min($max, $count)) : 1;
    }

    /** A message: its words, and the images that went with it, as the page shows them. */
    protected static function message(array $data): array
    {
        $text = is_string($data['text'] ?? null) ? trim(mb_substr($data['text'], 0, self::MAX_TEXT)) : '';
        if ($text === '') {
            throw new HttpError(400, 'invalid_field', 'text must say something.', ['field' => 'text']);
        }
        $images = [];
        foreach (is_array($data['images'] ?? null) ? array_slice($data['images'], 0, CoverDesign::MAX_PASTED) : [] as $image) {
            $id = is_array($image) && is_string($image['id'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $image['id']) === 1 ? $image['id'] : null;
            $shown = is_array($image) && is_string($image['shown'] ?? null) && strlen($image['shown']) <= self::MAX_SHOWN
                && preg_match('#\Adata:image/(jpeg|png|webp);base64,[A-Za-z0-9+/=]+\z#', $image['shown']) === 1 ? $image['shown'] : null;
            if ($id !== null) {
                $images[] = ['id' => $id, 'shown' => $shown];
            }
        }
        return [$text, $images];
    }

    /** The images of a style with those of a message, the newest MAX_PASTED (the page's withImages). */
    protected static function withImages(array $style, array $images): array
    {
        $all = array_values(array_unique([...($style['images'] ?? []), ...$images]));
        $style['images'] = $all === [] ? null : array_slice($all, -CoverDesign::MAX_PASTED);
        return $style;
    }

    /** What a preview was when it was applied, to tell whether it is still what the conversation shows. */
    protected static function digest(array $preview): string
    {
        return sha1(json_encode($preview, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Leaves out the keys whose value is null, as the page's JSON did. */
    protected static function compact(array $value): array
    {
        return array_filter($value, static fn (mixed $one): bool => $one !== null);
    }

    /** A conversation's log as the routes take it: the newest entries, ending with the message. */
    /**
     * Google's search suggestions of an answer Gemini found on Google
     * (AiController::search), to show with what it says, as its terms ask:
     * ['search' => [...]] to add to the entry, or nothing.
     *
     * @return array{search?: list<string>}
     */
    protected static function search(?array ...$results): array
    {
        $search = [];
        foreach ($results as $result) {
            foreach (is_array($result['search'] ?? null) ? $result['search'] : [] as $html) {
                if (is_string($html) && $html !== '' && !in_array($html, $search, true)) {
                    $search[] = $html;
                }
            }
        }
        return $search === [] ? [] : ['search' => array_slice($search, 0, self::MAX_SEARCH)];
    }

    protected static function lastEntries(array $log, int $max = 80): array
    {
        return count($log) > $max ? array_values(array_slice($log, -$max)) : $log;
    }
}

<?php

declare(strict_types=1);

namespace Foliore\Ai\Work;

use Foliore\Http\HttpError;

/**
 * Several books' details filled in together (the page's AiBatchFillDialog),
 * done on the server: one request per book, the first book of each set
 * before the others, each with the books already filled in as examples of
 * the batch's style; then a conversation that changes the books asked.
 * Nothing changes in the books: the page saves the previews kept.
 */
final class BatchWork extends Work
{
    /** Books already filled in that each request gets as examples of the batch's style. */
    private const EXAMPLES = 6;
    private const MAX_PROMPT = 8000;
    /** The fields of a preview books/update takes, as examples of the style. */
    private const FIELDS = ['title', 'subtitle', 'authors', 'sortAuthor', 'language', 'publisher', 'publishedDate', 'description', 'tags', 'isbn', 'identifiers', 'seriesName', 'seriesIndex'];

    public function fresh(array $data): array
    {
        return self::base() + [
            'bookIds' => $data['bookIds'],
            'language' => $data['uiLanguage'] ?? 'en',
            'prompt' => '',
            'results' => [],
            'round' => null,
            'chat' => null,
            'counters' => ['message' => 0, 'round' => 0],
            'error' => null,
            'chatError' => null,
            'returned' => null,
        ];
    }

    public function act(array $state, string $action, array $data): array
    {
        if (is_string($data['prompt'] ?? null) && trim($data['prompt']) !== '') {
            $state['prompt'] = mb_substr(trim($data['prompt']), 0, self::MAX_PROMPT);
        }
        $state['language'] = $data['uiLanguage'] ?? $state['language'];
        // The books as the page has them now, edited and not saved yet: what the AI starts from.
        if (is_array($data['drafts'] ?? null)) {
            $state['drafts'] = self::drafts($data['drafts'], $state['bookIds']) + ($state['drafts'] ?? []);
        }
        return match ($action) {
            'generate' => $this->settle($this->generate($state, $data)),
            'ask' => $this->settle($this->ask($state, $data)),
            'stop' => $this->stop($state),
            default => throw new HttpError(400, 'invalid_field', 'Unknown action.', ['field' => 'action']),
        };
    }

    /**
     * The books asked filled in, in the page's order (the first book of each
     * set before the others), the very first alone, then two at a time.
     */
    private function generate(array $state, array $data): array
    {
        if (self::active($state) !== []) {
            throw new HttpError(409, 'ai_busy', 'The AI is still at work in this conversation.');
        }
        $order = array_values(array_filter(self::ids($data['order'] ?? null, count($state['bookIds'])), static fn (string $id): bool => in_array($id, $state['bookIds'], true)));
        if ($order === []) {
            throw new HttpError(400, 'invalid_field', 'order must list the books to fill in.', ['field' => 'order']);
        }
        $sets = is_array($data['sets'] ?? null) ? $data['sets'] : [];
        $references = is_array($data['references'] ?? null) ? $data['references'] : [];
        $notes = is_string($data['notes'] ?? null) && trim($data['notes']) !== '' ? mb_substr(trim($data['notes']), 0, self::MAX_PROMPT) : null;
        $round = 'f' . ++$state['counters']['round'];
        $state['error'] = null;
        $state['round'] = ['key' => $round, 'ids' => $order, 'notes' => $notes, 'references' => self::ids($data['picked'] ?? null, 12)];
        foreach ($order as $id) {
            unset($state['results'][$id]);
        }
        $lead = null;
        foreach ($order as $id) {
            $item = ['type' => 'fill', 'book' => $id, 'round' => $round, 'set' => is_string($sets[$id] ?? null) ? $sets[$id] : $id,
                'notes' => $notes, 'references' => self::ids($references[$id] ?? null, 12), 'draft' => $state['drafts'][$id] ?? null];
            $added = $this->add($state, $item, $lead === null ? [] : [$lead]);
            $lead ??= $added;
        }
        return $state;
    }

    /** A message to the AI; one sent while it works steers it. */
    private function ask(array $state, array $data): array
    {
        if ($state['chat'] === null) {
            throw new HttpError(409, 'ai_no_conversation', 'The conversation starts with the first previews.');
        }
        [$text] = self::message($data);
        if (self::active($state) !== []) {
            $state = $this->stop($state);
        }
        $key = 'm' . ++$state['counters']['message'];
        $state['chat']['log'][] = ['kind' => 'user', 'key' => $key, 'text' => $text];
        $state['chatError'] = null;
        $state['returned'] = null;
        $this->add($state, ['type' => 'chat', 'message' => $key]);
        return $state;
    }

    public function execute(array $item, array $state, callable $ask): array
    {
        if ($item['type'] === 'fill') {
            // Each request gets the books already filled in as examples, those of its own set first.
            $mine = [];
            $others = [];
            foreach ($state['results'] as $id => $result) {
                if (is_array($result['preview'] ?? null)) {
                    $example = array_intersect_key($result['preview'], array_flip(self::FIELDS));
                    if (($result['set'] ?? null) === $item['set']) {
                        $mine[] = $example;
                    } else {
                        $others[] = $example;
                    }
                }
            }
            try {
                $answer = $ask('ai/metadata-batch', self::compact([
                    'ids' => [$item['book']], 'prompt' => $state['prompt'], 'notes' => $item['notes'], 'uiLanguage' => $state['language'],
                    'examples' => array_slice([...$mine, ...$others], 0, self::EXAMPLES), 'references' => $item['references'] === [] ? null : $item['references'],
                    'drafts' => ($item['draft'] ?? null) === null ? null : [$item['book'] => $item['draft']],
                ]));
            } catch (HttpError $error) {
                // A book that could not be filled in shows as missing, to try again; only a failure every request would meet stops the rest.
                if (in_array($error->errorCode, self::FINAL, true)) {
                    throw $error;
                }
                return ['entry' => null, 'failure' => self::failure($error)];
            }
            foreach (is_array($answer['books'] ?? null) ? $answer['books'] : [] as $entry) {
                if (($entry['id'] ?? null) === $item['book']) {
                    return ['entry' => $entry] + self::search($answer);
                }
            }
            return ['entry' => null] + self::search($answer);
        }
        $context = $state['chat']['context'];
        $log = [];
        foreach ($state['chat']['log'] as $entry) {
            $log[] = match ($entry['kind']) {
                'user' => ['kind' => 'user', 'text' => $entry['text']],
                'assistant' => ['kind' => 'assistant', 'text' => $entry['text'], 'books' => $entry['books']],
                default => ['kind' => 'previews', 'books' => $entry['books']],
            };
            if (($entry['key'] ?? null) === $item['message']) {
                break;
            }
        }
        return $ask('ai/metadata-batch-chat', self::compact([
            'ids' => $state['bookIds'], 'prompt' => $state['prompt'], 'notes' => $context['notes'], 'uiLanguage' => $state['language'],
            'references' => $context['references'] === [] ? null : $context['references'], 'log' => self::lastEntries($log),
            'drafts' => ($state['drafts'] ?? []) === [] ? null : $state['drafts'],
        ]));
    }

    protected function applied(array $state, array $item, ?array $result, ?array $failure): array
    {
        if ($item['type'] === 'fill') {
            $entry = $result['entry'] ?? null;
            $state['results'][$item['book']] = ['current' => $entry['current'] ?? null, 'preview' => is_array($entry['preview'] ?? null) ? $entry['preview'] : null,
                'set' => $item['set'], 'round' => $item['round']] + self::search($result);
            $shown = $failure ?? ($result['failure'] ?? null);
            if ($item['run'] === $state['run'] && self::shown($shown)) {
                $state['error'] = $shown;
            }
            return $this->roundEnded($state, $item);
        }
        // Stopped, or another message came meanwhile: the answer is left, and the message stays.
        if ($item['run'] !== $state['run'] || $failure !== null && !self::shown($failure)) {
            return $state;
        }
        if ($failure !== null) {
            foreach ($state['chat']['log'] as $index => $entry) {
                if (($entry['key'] ?? null) === $item['message']) {
                    $state['returned'] = ['key' => $item['message'], 'text' => $entry['text'], 'images' => []];
                    array_splice($state['chat']['log'], $index, 1);
                    break;
                }
            }
            $state['chatError'] = $failure;
            return $state;
        }
        $answer = $result['answer'] ?? [];
        $books = [];
        $before = [];
        foreach (is_array($answer['books'] ?? null) ? $answer['books'] : [] as $book) {
            $id = $book['id'] ?? null;
            if (is_string($id) && isset($state['results'][$id]) && is_array($book['preview'] ?? null)) {
                $books[] = ['id' => $id, 'preview' => $book['preview']];
                // What the book was before, for the page to show what the answer changed.
                $before[$id] = $state['results'][$id]['preview'] ?? $state['results'][$id]['current'];
                $state['results'][$id]['preview'] = $book['preview'];
            }
        }
        $state['chat']['log'][] = ['kind' => 'assistant', 'key' => 'm' . ++$state['counters']['message'], 'text' => (string) ($answer['reply'] ?? ''),
            'books' => $books, 'before' => (object) $before] + self::search($result);
        return $state;
    }

    /**
     * Once every book of a round is done, the books a failure left unasked
     * show as missing, and the round goes into the conversation, in the
     * batch's order.
     */
    private function roundEnded(array $state, array $item): array
    {
        foreach ($state['work'] as $other) {
            if ($other['type'] === 'fill' && ($other['round'] ?? null) === $item['round'] && in_array($other['state'], ['pending', 'running'], true)) {
                return $state;
            }
        }
        $round = $state['round'];
        if (($round['key'] ?? null) !== $item['round']) {
            return $state;
        }
        $made = [];
        $searched = [];
        foreach ($state['bookIds'] as $id) {
            if (!in_array($id, $round['ids'], true)) {
                continue;
            }
            $state['results'][$id] ??= ['current' => null, 'preview' => null, 'set' => $id, 'round' => $round['key']];
            if ($state['results'][$id]['round'] === $round['key'] && $state['results'][$id]['preview'] !== null) {
                $made[] = ['id' => $id, 'preview' => $state['results'][$id]['preview']];
                $searched[] = $state['results'][$id];
            }
        }
        $state['round'] = null;
        if ($made === []) {
            return $state;
        }
        $entry = ['kind' => 'previews', 'key' => 'm' . ++$state['counters']['message'], 'books' => $made] + self::search(...$searched);
        if ($state['chat'] === null) {
            $state['chat'] = ['context' => ['notes' => $round['notes'], 'references' => $round['references']], 'log' => [$entry]];
        } else {
            $state['chat']['log'][] = $entry;
        }
        return $state;
    }

    /** The books whose previews were saved: the page shows them as applied until the AI brings them again. */
    public function markApplied(array $state, array $data): array
    {
        $applied = $state['applied'] ?? [];
        foreach (self::ids($data['books'] ?? null, count($state['bookIds'])) as $id) {
            $preview = $state['results'][$id]['preview'] ?? null;
            if (is_array($preview)) {
                $applied[$id] = self::digest($preview);
            }
        }
        $state['applied'] = $applied;
        return $state;
    }

    public function view(array $state): array
    {
        $applied = [];
        foreach ($state['applied'] ?? [] as $id => $digest) {
            $preview = $state['results'][(string) $id]['preview'] ?? null;
            if (is_array($preview) && $digest === self::digest($preview)) {
                $applied[] = (string) $id;
            }
        }
        return [
            'bookIds' => $state['bookIds'],
            'results' => (object) array_map(static fn (array $result): array => ['current' => $result['current'], 'preview' => $result['preview']], $state['results']),
            'applied' => $applied,
            'chat' => $state['chat'],
            'busy' => $this->busy($state),
            'error' => $state['error'],
            'chatError' => $state['chatError'],
            'returned' => $state['returned'],
        ];
    }

    /**
     * The books' details as the page sent them, for books of the batch.
     *
     * @param list<string> $bookIds
     * @return array<string, array>
     */
    private static function drafts(array $sent, array $bookIds): array
    {
        $drafts = [];
        foreach ($bookIds as $id) {
            if (is_array($sent[$id] ?? null)) {
                $clean = \Foliore\Metadata\Fields::sanitize($sent[$id]);
                if ($clean['title'] !== '') {
                    $drafts[$id] = $clean;
                }
            }
        }
        return $drafts;
    }

    protected function busy(array $state): mixed
    {
        $active = self::active($state);
        if (in_array('chat', array_column($active, 'type'), true)) {
            return 'chat';
        }
        if ($state['round'] === null || $active === []) {
            return null;
        }
        $done = 0;
        foreach ($state['round']['ids'] as $id) {
            $done += isset($state['results'][$id]) ? 1 : 0;
        }
        return ['done' => $done, 'total' => count($state['round']['ids'])];
    }

    protected function progress(array $state): array
    {
        $busy = $this->busy($state);
        return is_array($busy) ? ['what' => 'filling'] + $busy : ['what' => $busy ?? 'filling'];
    }

    protected function summary(array $state): array
    {
        $last = $state['chat'] === null ? null : end($state['chat']['log']);
        return match ($last['kind'] ?? null) {
            'user' => ['who' => 'me', 'text' => mb_substr($last['text'], 0, 200)],
            'assistant' => ['who' => 'ai', 'text' => mb_substr($last['text'], 0, 200)],
            'previews' => ['who' => 'ai', 'filled' => count($last['books'])],
            default => [],
        } + ['failed' => $state['error'] !== null || $state['chatError'] !== null];
    }
}

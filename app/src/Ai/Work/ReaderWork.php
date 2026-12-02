<?php

declare(strict_types=1);

namespace Foliore\Ai\Work;

use Foliore\Http\HttpError;

/**
 * The conversation about a book in the reader (the page's ReaderChat). The
 * AI looks in the book through tools that run in the page, so its work stays
 * there: the server keeps the conversation, to go on with it next time the
 * book is open, and lists it with the others.
 */
final class ReaderWork extends Work
{
    /** What the page shows and what goes back to the AI, at most: the oldest exchanges go first. */
    private const MAX_ENTRIES = 400_000;
    private const MAX_ITEMS = 600_000;

    public function fresh(array $data): array
    {
        return self::base() + ['bookId' => $data['bookIds'][0], 'entries' => [], 'items' => []];
    }

    public function act(array $state, string $action, array $data): array
    {
        if ($action !== 'save') {
            throw new HttpError(400, 'invalid_field', 'Unknown action.', ['field' => 'action']);
        }
        $state['entries'] = self::kept($data['entries'] ?? null, self::MAX_ENTRIES, static fn (array $entry): bool => ($entry['who'] ?? null) === 'me');
        $state['items'] = self::kept($data['items'] ?? null, self::MAX_ITEMS, static fn (array $item): bool => ($item['role'] ?? null) === 'user');
        return $this->settle($state);
    }

    public function execute(array $item, array $state, callable $ask): array
    {
        throw new \LogicException('The reader\'s conversation has no work on the server.');
    }

    protected function applied(array $state, array $item, ?array $result, ?array $failure): array
    {
        return $state;
    }

    public function view(array $state): array
    {
        return ['bookId' => $state['bookId'], 'entries' => $state['entries'], 'items' => $state['items']];
    }

    protected function busy(array $state): mixed
    {
        return null;
    }

    protected function progress(array $state): array
    {
        return [];
    }

    protected function summary(array $state): array
    {
        $last = end($state['entries']);
        if (!is_array($last)) {
            return [];
        }
        $text = ($last['who'] ?? null) === 'me' ? ($last['text'] ?? '') : ($last['reply'] ?? '');
        return ['who' => ($last['who'] ?? null) === 'me' ? 'me' : 'ai', 'text' => mb_substr(is_string($text) ? $text : '', 0, 200)];
    }

    /**
     * A list the page sent, without its oldest exchanges past $max bytes:
     * it then starts with what the reader said ($starts).
     */
    private static function kept(mixed $list, int $max, callable $starts): array
    {
        if (!is_array($list) || !array_is_list($list)) {
            throw new HttpError(400, 'invalid_field', 'The conversation must be a list.', ['field' => 'entries']);
        }
        $list = array_values(array_filter($list, 'is_array'));
        while ($list !== [] && strlen(json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '') > $max) {
            $next = null;
            foreach ($list as $index => $one) {
                if ($index > 0 && $starts($one)) {
                    $next = $index;
                    break;
                }
            }
            $list = $next === null ? [] : array_slice($list, $next);
        }
        return $list;
    }
}

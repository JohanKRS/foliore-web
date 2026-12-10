<?php

declare(strict_types=1);

namespace Foliore\Ai\Work;

use Foliore\Http\HttpError;

/**
 * The conversation about the whole library (the page's LibraryChat), opened
 * from the ✦: questions about the books and the person's taste, and changes
 * to many books at once. The AI sees one line per book and asks for a book's
 * whole details when it needs them (a look, then another answer); the
 * changes it proposes are applied by the person, and can be undone
 * (Api\AiConversationController, which saves them in the books).
 */
final class LibraryWork extends Work
{
    /** Times the AI may look up books before it answers a message. */
    public const LOOKS = 3;
    /** The longest title a conversation takes from its first message. */
    private const TITLE = 120;

    public function fresh(array $data): array
    {
        return self::base() + [
            'language' => $data['uiLanguage'] ?? 'en',
            'numbers' => [],
            'log' => [],
            'title' => null,
            'counters' => ['message' => 0],
            'chatError' => null,
            'returned' => null,
        ];
    }

    public function act(array $state, string $action, array $data): array
    {
        $state['language'] = $data['uiLanguage'] ?? $state['language'];
        return match ($action) {
            'ask' => $this->settle($this->ask($state, $data)),
            'stop' => $this->stop($state),
            default => throw new HttpError(400, 'invalid_field', 'Unknown action.', ['field' => 'action']),
        };
    }

    /** A message to the AI; one sent while it works steers it. */
    private function ask(array $state, array $data): array
    {
        [$text] = self::message($data);
        if (self::active($state) !== []) {
            $state = $this->stop($state);
        }
        $key = 'm' . ++$state['counters']['message'];
        $state['log'][] = ['kind' => 'user', 'key' => $key, 'text' => $text];
        $state['title'] ??= self::title($text);
        $state['chatError'] = null;
        $state['returned'] = null;
        $this->add($state, ['type' => 'chat', 'message' => $key]);
        return $state;
    }

    public function execute(array $item, array $state, callable $ask): array
    {
        $log = [];
        $looks = 0;
        foreach ($state['log'] as $entry) {
            $log[] = match ($entry['kind']) {
                'user' => ['kind' => 'user', 'text' => $entry['text']],
                'look' => ['kind' => 'look', 'bookIds' => $entry['bookIds']],
                default => ['kind' => 'assistant', 'text' => $entry['text'], 'bookIds' => $entry['bookIds'], 'changes' => $entry['changes'],
                    'applied' => $entry['applied'], 'undone' => $entry['undone']],
            };
            $looks = $entry['kind'] === 'user' ? 0 : ($entry['kind'] === 'look' ? $looks + 1 : $looks);
        }
        return $ask('ai/library-chat', ['numbers' => $state['numbers'], 'log' => self::fromMessage(self::lastEntries($log, 60)),
            'uiLanguage' => $state['language'], 'final' => $looks >= self::LOOKS]);
    }

    protected function applied(array $state, array $item, ?array $result, ?array $failure): array
    {
        // Stopped, or another message came meanwhile: the answer is left.
        if ($item['run'] !== $state['run'] || $failure !== null && !self::shown($failure)) {
            return $state;
        }
        if ($failure !== null) {
            // The message goes back to the page's box, to send again, with what the AI looked up for it.
            $at = null;
            foreach ($state['log'] as $index => $entry) {
                if (($entry['key'] ?? null) === $item['message']) {
                    $at = $index;
                }
            }
            if ($at !== null) {
                $state['returned'] = ['key' => $item['message'], 'text' => $state['log'][$at]['text'], 'images' => []];
                array_splice($state['log'], $at);
            }
            $state['chatError'] = $failure;
            return $state;
        }
        if (is_array($result['numbers'] ?? null)) {
            $state['numbers'] = $result['numbers'];
        }
        $answer = $result['answer'] ?? [];
        $lookup = array_values(array_filter(is_array($answer['lookup'] ?? null) ? $answer['lookup'] : [], 'is_string'));
        if ($lookup !== [] && trim((string) ($answer['reply'] ?? '')) === '') {
            $state['log'][] = ['kind' => 'look', 'key' => 'm' . ++$state['counters']['message'], 'bookIds' => $lookup] + self::search($result);
            $this->add($state, ['type' => 'chat', 'message' => $item['message']]);
            return $state;
        }
        $state['log'][] = [
            'kind' => 'assistant',
            'key' => 'm' . ++$state['counters']['message'],
            'text' => (string) ($answer['reply'] ?? ''),
            'bookIds' => array_values(array_filter(is_array($answer['bookIds'] ?? null) ? $answer['bookIds'] : [], 'is_string')),
            'changes' => is_array($answer['changes'] ?? null) ? array_values($answer['changes']) : [],
            'applied' => null,
            'undone' => false,
            'previous' => [],
        ] + self::search($result);
        return $state;
    }

    /**
     * The answer whose changes the person wants: its entry, and the changes
     * chosen (all of them without a list), checked.
     *
     * @return array{0: array, 1: list<int>} the entry, and the indices of its changes chosen
     */
    public function changesOf(array $state, array $data): array
    {
        foreach ($state['log'] as $entry) {
            if ($entry['kind'] === 'assistant' && is_string($data['key'] ?? null) && $entry['key'] === $data['key'] && $entry['changes'] !== []) {
                $all = array_keys($entry['changes']);
                $chosen = is_array($data['changes'] ?? null) ? array_values(array_unique(array_filter($data['changes'], static fn (mixed $index): bool => is_int($index) && isset($entry['changes'][$index])))) : $all;
                sort($chosen);
                if ($chosen === []) {
                    throw new HttpError(400, 'invalid_field', 'changes must name changes of this answer.', ['field' => 'changes']);
                }
                return [$entry, $chosen];
            }
        }
        throw new HttpError(400, 'invalid_field', 'key must name an answer of this conversation with changes.', ['field' => 'key']);
    }

    /**
     * Changes of an answer were saved in the books ($previous: what each
     * field was, by index, to undo them), or undone ($previous null).
     *
     * @param list<int> $indices
     * @param array<int, mixed>|null $previous
     */
    public function recorded(array $state, string $key, array $indices, ?array $previous): array
    {
        foreach ($state['log'] as $index => $entry) {
            if (($entry['key'] ?? null) === $key && $entry['kind'] === 'assistant') {
                $state['log'][$index]['applied'] = $previous === null ? null : $indices;
                $state['log'][$index]['undone'] = $previous === null;
                $state['log'][$index]['previous'] = $previous ?? [];
            }
        }
        return $this->settle($state);
    }

    public function view(array $state): array
    {
        $log = [];
        foreach ($state['log'] as $entry) {
            unset($entry['previous']);
            $log[] = $entry;
        }
        return ['log' => $log, 'busy' => $this->busy($state), 'chatError' => $state['chatError'], 'returned' => $state['returned']];
    }

    protected function busy(array $state): mixed
    {
        return self::active($state) === [] ? null : 'chat';
    }

    protected function progress(array $state): array
    {
        $last = end($state['log']);
        return ['what' => is_array($last) && $last['kind'] === 'look' ? 'look' : 'chat'];
    }

    protected function summary(array $state): array
    {
        $last = null;
        foreach ($state['log'] as $entry) {
            if ($entry['kind'] !== 'look') {
                $last = $entry;
            }
        }
        $said = match ($last['kind'] ?? null) {
            'user' => ['who' => 'me', 'text' => mb_substr($last['text'], 0, 200)],
            'assistant' => ['who' => 'ai', 'text' => mb_substr($last['text'], 0, 200)],
            default => [],
        };
        return ($state['title'] === null ? [] : ['title' => $state['title']]) + $said + ['failed' => $state['chatError'] !== null];
    }

    /** A conversation's log as the route takes it: from a message of the person's on. */
    private static function fromMessage(array $log): array
    {
        while ($log !== [] && $log[0]['kind'] !== 'user') {
            array_shift($log);
        }
        return $log;
    }

    /** The first message, as the conversation's name in the list. */
    private static function title(string $text): string
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', $text));
        return mb_strlen($line) > self::TITLE ? rtrim(mb_substr($line, 0, self::TITLE - 1)) . '…' : $line;
    }
}

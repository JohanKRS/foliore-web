<?php

declare(strict_types=1);

namespace Foliore\Ai\Work;

use Foliore\Http\HttpError;

/**
 * A book's details filled and checked on the web, and the conversation
 * beside the preview (the page's AiMetadataDialog), done on the server.
 * Nothing changes in the book: the page applies the preview to its editor.
 */
final class MetadataWork extends Work
{
    /** The prompt and the notes, at most. */
    private const MAX_PROMPT = 8000;

    public function fresh(array $data): array
    {
        return self::base() + [
            'bookId' => $data['bookIds'][0],
            'draft' => $data['metadata'] ?? [],
            'language' => $data['uiLanguage'] ?? 'en',
            'prompt' => '',
            'preview' => null,
            'chat' => null,
            'counters' => ['message' => 0],
            'error' => null,
            'chatError' => null,
            'returned' => null,
        ];
    }

    public function act(array $state, string $action, array $data): array
    {
        if (is_array($data['metadata'] ?? null)) {
            $state['draft'] = $data['metadata'];
        }
        if (is_string($data['prompt'] ?? null) && trim($data['prompt']) !== '') {
            $state['prompt'] = mb_substr(trim($data['prompt']), 0, self::MAX_PROMPT);
        }
        $state['language'] = $data['uiLanguage'] ?? $state['language'];
        return match ($action) {
            'generate' => $this->settle($this->generate($state, $data)),
            'ask' => $this->settle($this->ask($state, $data)),
            'stop' => $this->stop($state),
            default => throw new HttpError(400, 'invalid_field', 'Unknown action.', ['field' => 'action']),
        };
    }

    /** A new preview of every field, from the book as the editor has it. */
    private function generate(array $state, array $data): array
    {
        if (self::active($state) !== []) {
            throw new HttpError(409, 'ai_busy', 'The AI is still at work in this conversation.');
        }
        $state['error'] = null;
        $this->add($state, ['type' => 'preview', 'notes' => self::notes($data), 'references' => self::ids($data['references'] ?? null, 12)]);
        return $state;
    }

    /** A message to the AI; one sent while it works steers it. */
    private function ask(array $state, array $data): array
    {
        if ($state['chat'] === null) {
            throw new HttpError(409, 'ai_no_conversation', 'The conversation starts with the first preview.');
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
        $book = ['id' => $state['bookId'], 'metadata' => $state['draft'], 'prompt' => $state['prompt'], 'uiLanguage' => $state['language']];
        if ($item['type'] === 'preview') {
            return $ask('ai/metadata', self::compact($book + ['notes' => $item['notes'], 'references' => $item['references'] === [] ? null : $item['references']]));
        }
        $context = $state['chat']['context'];
        $log = [];
        foreach ($state['chat']['log'] as $entry) {
            $log[] = match ($entry['kind']) {
                'user' => ['kind' => 'user', 'text' => $entry['text']],
                'assistant' => self::compact(['kind' => 'assistant', 'text' => $entry['text'], 'preview' => $entry['preview']]),
                default => self::compact(['kind' => 'preview', 'preview' => $entry['preview'], 'note' => $entry['note'] ?: null]),
            };
            if (($entry['key'] ?? null) === $item['message']) {
                break;
            }
        }
        return $ask('ai/metadata-chat', self::compact($book + ['notes' => $context['notes'],
            'references' => $context['references'] === [] ? null : $context['references'], 'log' => self::lastEntries($log)]));
    }

    protected function applied(array $state, array $item, ?array $result, ?array $failure): array
    {
        // Stopped, or another message came meanwhile: the answer is left.
        if ($item['run'] !== $state['run'] || $failure !== null && !self::shown($failure)) {
            return $state;
        }
        if ($item['type'] === 'preview') {
            if ($failure !== null) {
                $state['error'] = $failure;
                return $state;
            }
            $entry = ['kind' => 'preview', 'key' => 'm' . ++$state['counters']['message'], 'preview' => $result['preview'] ?? null, 'note' => (string) ($result['note'] ?? '')]
                + self::search($result);
            $state['preview'] = $entry['preview'];
            if ($state['chat'] === null) {
                $state['chat'] = ['context' => ['notes' => $item['notes'], 'references' => $item['references']], 'log' => [$entry]];
            } else {
                $state['chat']['log'][] = $entry;
            }
            return $state;
        }
        if ($failure !== null) {
            // The message goes back to the page's box, to send again.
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
        $preview = is_array($answer['preview'] ?? null) ? $answer['preview'] : null;
        // What the preview was before, for the page to show what the answer changed.
        $state['chat']['log'][] = ['kind' => 'assistant', 'key' => 'm' . ++$state['counters']['message'], 'text' => (string) ($answer['reply'] ?? ''),
            'preview' => $preview, 'before' => $preview === null ? null : $state['preview']] + self::search($result);
        if ($preview !== null) {
            $state['preview'] = $preview;
        }
        return $state;
    }

    /**
     * The preview saved in the book, named by the entry of the conversation
     * that brought it: the page shows it as applied until the AI brings
     * another one.
     */
    public function markApplied(array $state, array $data): array
    {
        foreach ($state['chat']['log'] ?? [] as $entry) {
            if (is_string($data['key'] ?? null) && ($entry['key'] ?? null) === $data['key'] && is_array($entry['preview'] ?? null)) {
                $state['applied'] = [$state['bookId'] => self::digest($entry['preview'])];
                return $state;
            }
        }
        throw new HttpError(400, 'invalid_field', 'key must name a preview of this conversation.', ['field' => 'key']);
    }

    public function view(array $state): array
    {
        $applied = $state['applied'][$state['bookId']] ?? null;
        return [
            'bookId' => $state['bookId'],
            'preview' => $state['preview'],
            'applied' => $applied !== null && is_array($state['preview']) && $applied === self::digest($state['preview']),
            'chat' => $state['chat'],
            'busy' => $this->busy($state),
            'error' => $state['error'],
            'chatError' => $state['chatError'],
            'returned' => $state['returned'],
        ];
    }

    protected function busy(array $state): mixed
    {
        $types = array_column(self::active($state), 'type');
        return in_array('chat', $types, true) ? 'chat' : (in_array('preview', $types, true) ? 'preview' : null);
    }

    protected function progress(array $state): array
    {
        return ['what' => $this->busy($state) ?? 'preview'];
    }

    protected function summary(array $state): array
    {
        $last = $state['chat'] === null ? null : end($state['chat']['log']);
        return match ($last['kind'] ?? null) {
            'user' => ['who' => 'me', 'text' => mb_substr($last['text'], 0, 200)],
            'assistant' => ['who' => 'ai', 'text' => mb_substr($last['text'], 0, 200)],
            'preview' => ['who' => 'ai', 'preview' => true],
            default => [],
        } + ['failed' => $state['error'] !== null || $state['chatError'] !== null];
    }

    private static function notes(array $data): ?string
    {
        $notes = is_string($data['notes'] ?? null) ? trim(mb_substr($data['notes'], 0, self::MAX_PROMPT)) : '';
        return $notes === '' ? null : $notes;
    }
}

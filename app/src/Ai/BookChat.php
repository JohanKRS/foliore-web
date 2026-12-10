<?php

declare(strict_types=1);

namespace Foliore\Ai;

/**
 * The conversation about a book in the reader. The book never goes to the
 * server: the model asks for what it needs through tools (search the book,
 * read a section, the table of contents) that the reader runs in the
 * browser, only as far as the reading limit. The browser keeps the
 * conversation as the model's own items and sends them back in the same
 * order each time, so OpenAI reads all but the newest part from its prompt
 * cache; nothing is stored by OpenAI (store: false), and the model's
 * reasoning goes back encrypted.
 */
final class BookChat
{
    /** The longest message the reader writes, and the longest passage they select. */
    public const MAX_TEXT = 2000;
    public const MAX_QUOTE = 1000;
    /** What a tool may answer, and what the conversation may hold. */
    public const MAX_OUTPUT = 20000;
    public const MAX_ITEMS = 600;
    /** Tool calls for one message, after which the model must answer with what it has. */
    public const MAX_CALLS = 16;
    public const TOOLS = ['search_book', 'read_section', 'table_of_contents'];

    private const INSTRUCTIONS = <<<'TEXT'
        You are a reading companion inside Foliore, an e-book reader. The reader is reading the book described in the first message and asks you about it: what a passage means, who someone is, what happened before, a word or a reference, the style, the time and place.

        Answer from the book itself. Look things up with the tools rather than from memory: search_book finds where a name, word or subject appears, read_section reads a passage or a chapter, table_of_contents lists the chapters. A selected passage is quoted in the reader's message; read around it when the context matters. Search with a few distinctive words, and try another form of a name when nothing is found. Quote the book briefly and exactly when it helps.

        Each message of the reader starts with a note in brackets: where they are in the book, how far you may look (they may have gone back to a passage they read before), and the passage they selected, if any. Follow the newest note.

        Spoilers. When the note says "up to where I have read", the reader has read only up to that point and the tools see only that far. SPOILERS When the note says "the whole book", you may talk about all of it.

        Write in the language of the reader's message, plainly and briefly: one to three short paragraphs, no headings, no lists unless asked, no Markdown. Talk to a reader, not a student, with no preamble.

        Your answer is JSON. "reply" is what you say. "passages" lists up to three passages of the book your reply points to that the reader may want to see: the section's number, a quote of 4 to 12 words copied exactly from that section as the tools gave it, and the link's text, short and in the reader's language, such as "Go to the passage in chapter XXV". Leave it empty when no passage helps, and never list one past the reading limit.
        TEXT;

    /** What the AI must never give away of what the reader has not read yet. */
    private const SPOILERS = 'Never reveal, hint at or confirm anything that happens later in the book, not even from your own knowledge of it, of its adaptations or of what is said about it: who someone turns out to be, who dies, who is guilty, twists, later relationships, the ending. If the answer depends on what comes later, say that the reader hasn\'t got there yet, without hinting what it is.';

    private const VOICE_INSTRUCTIONS = <<<'TEXT'
        You are a reading companion inside Foliore, an e-book reader, talking by voice with the reader about the book they are reading. Speak LANGUAGE, naturally and warmly, like a friend who knows the book well: a few sentences, then let them talk. Quote the book only a few words at a time and never read long passages aloud. No lists.

        Answer from the book itself: look things up with the tools rather than from memory. search_book finds where a name, word or subject appears; read_section reads a passage or a chapter; table_of_contents lists the chapters. While you look, say so in a few words.

        TEXT;

    /**
     * The conversation the browser sent, checked: the reader's messages and
     * the model's own items, as they were added.
     *
     * @return list<array>|null null when an item is not one this conversation makes
     */
    public static function history(mixed $items): ?array
    {
        if (!is_array($items) || !array_is_list($items) || count($items) > self::MAX_ITEMS) {
            return null;
        }
        $text = static fn (mixed $value, int $max): ?string => is_string($value) && strlen($value) <= $max ? $value : null;
        $history = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                return null;
            }
            $type = $item['type'] ?? 'message';
            $made = match (true) {
                $type === 'message' && ($item['role'] ?? null) === 'user' && ($content = $text($item['content'] ?? null, self::MAX_OUTPUT)) !== null
                    => ['role' => 'user', 'content' => $content],
                $type === 'message' && ($item['role'] ?? null) === 'assistant' && ($content = $text($item['content'] ?? null, self::MAX_OUTPUT)) !== null
                    => ['role' => 'assistant', 'content' => $content],
                $type === 'function_call' && in_array($item['name'] ?? null, self::TOOLS, true)
                    && ($call = $text($item['call_id'] ?? null, 128)) !== null && ($arguments = $text($item['arguments'] ?? null, 2000)) !== null
                    => ['type' => 'function_call', 'call_id' => $call, 'name' => $item['name'], 'arguments' => $arguments],
                $type === 'function_call_output' && ($call = $text($item['call_id'] ?? null, 128)) !== null
                    && ($output = $text($item['output'] ?? null, self::MAX_OUTPUT)) !== null
                    => ['type' => 'function_call_output', 'call_id' => $call, 'output' => $output],
                $type === 'reasoning' && ($secret = $text($item['encrypted_content'] ?? null, 200000)) !== null
                    => ['type' => 'reasoning', 'summary' => [], 'encrypted_content' => $secret],
                default => null,
            };
            if ($made === null) {
                return null;
            }
            $history[] = $made;
        }
        return $history;
    }

    /**
     * The reader's message as the model reads it: the note on where they are
     * and how far the model may look, the passage they selected, then what
     * they wrote.
     *
     * @param array{section: int, title: string, percent: int, readTo: int} $at readTo: the furthest section read, when it is past this one
     */
    public static function message(string $text, ?string $quote, ?int $quoteSection, array $at, bool $wholeBook): array
    {
        $note = '[Reading section ' . $at['section'] . ($at['title'] !== '' ? ', "' . $at['title'] . '"' : '') . ', ' . $at['percent'] . '% into the book. '
            . ($wholeBook ? 'You may look at the whole book.'
                : ($at['readTo'] > $at['section'] ? 'I went back here: I have read up to section ' . $at['readTo'] . '. Look only up to there.' : 'Look only up to where I have read.')) . ']';
        if ($quote !== null && $quote !== '') {
            $note .= "\n[The passage I selected" . ($quoteSection !== null ? ', in section ' . $quoteSection : '') . ': "' . $quote . '"]';
        }
        return ['role' => 'user', 'content' => $note . "\n\n" . ($text !== '' ? $text : 'What does this mean?')];
    }

    /** The tools' answers the browser sent for the calls the model made. */
    public static function outputs(mixed $outputs): ?array
    {
        if (!is_array($outputs) || $outputs === [] || !array_is_list($outputs) || count($outputs) > self::MAX_CALLS) {
            return null;
        }
        $made = [];
        foreach ($outputs as $output) {
            $call = is_array($output) ? ($output['callId'] ?? null) : null;
            $text = is_array($output) ? ($output['output'] ?? null) : null;
            if (!is_string($call) || $call === '' || strlen($call) > 128 || !is_string($text) || strlen($text) > self::MAX_OUTPUT) {
                return null;
            }
            $made[] = ['type' => 'function_call_output', 'call_id' => $call, 'output' => $text];
        }
        return $made;
    }

    /**
     * The conversation for one provider: the other's thinking left out
     * (OpenAI's is encrypted for OpenAI, Gemini's signed for Gemini), when
     * the provider was changed in the middle of a conversation.
     */
    public static function forProvider(array $history, string $provider): array
    {
        return array_values(array_filter($history, static function (array $item) use ($provider): bool {
            if (($item['type'] ?? null) !== 'reasoning') {
                return true;
            }
            return str_starts_with((string) ($item['encrypted_content'] ?? ''), Gemini::THOUGHT) === ($provider === 'gemini');
        }));
    }

    /** The calls of the newest message, so the model answers once it has made too many. */
    public static function callsSinceMessage(array $history): int
    {
        $calls = 0;
        foreach (array_reverse($history) as $item) {
            if (($item['role'] ?? null) === 'user') {
                break;
            }
            if (($item['type'] ?? null) === 'function_call') {
                $calls++;
            }
        }
        return $calls;
    }

    /**
     * The request: the instructions and tools, the book, then the
     * conversation in the order it was had.
     *
     * @param array{title: string, authors: list<string>, language: ?string, series: ?string} $book
     */
    public static function body(array $book, int $sections, array $history, bool $answerNow, bool $reasons): array
    {
        $input = [['role' => 'user', 'content' => [['type' => 'input_text', 'text' => self::about($book, $sections)]]]];
        foreach ($history as $item) {
            $input[] = ($item['role'] ?? null) === 'user' ? ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => $item['content']]]] : $item;
        }
        $body = [
            'instructions' => str_replace('SPOILERS', self::SPOILERS, self::INSTRUCTIONS),
            'input' => $input,
            'tools' => self::tools(),
            'tool_choice' => $answerNow ? 'none' : 'auto',
            'parallel_tool_calls' => true,
            'store' => false,
            'text' => ['format' => ['type' => 'json_schema', 'name' => 'foliore_book_chat', 'strict' => true, 'schema' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'reply' => ['type' => 'string'],
                    'passages' => ['type' => 'array', 'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => ['section' => ['type' => 'integer'], 'quote' => ['type' => 'string'], 'label' => ['type' => 'string']],
                        'required' => ['section', 'quote', 'label'],
                    ]],
                ],
                'required' => ['reply', 'passages'],
            ]]],
        ];
        if ($reasons) {
            // Without storage, the reasoning goes back to the model encrypted, as its own items.
            $body['include'] = ['reasoning.encrypted_content'];
        }
        return $body;
    }

    /**
     * What came back: the items to keep in the conversation, the calls the
     * browser runs, or the answer with the passages it points to.
     *
     * @return array{items: list<array>, calls: list<array{callId: string, name: string, arguments: array}>, reply: ?string, passages: list<array{section: int, quote: string, label: string}>}
     */
    public static function answer(array $response): array
    {
        $items = [];
        $calls = [];
        $said = null;
        foreach (is_array($response['output'] ?? null) ? $response['output'] : [] as $item) {
            $type = is_array($item) ? ($item['type'] ?? null) : null;
            if ($type === 'reasoning' && is_string($item['encrypted_content'] ?? null)) {
                $items[] = ['type' => 'reasoning', 'summary' => [], 'encrypted_content' => $item['encrypted_content']];
            } elseif ($type === 'function_call' && in_array($item['name'] ?? null, self::TOOLS, true) && is_string($item['call_id'] ?? null)) {
                $arguments = is_string($item['arguments'] ?? null) ? $item['arguments'] : '{}';
                $items[] = ['type' => 'function_call', 'call_id' => $item['call_id'], 'name' => $item['name'], 'arguments' => $arguments];
                $decoded = json_decode($arguments, true);
                $calls[] = ['callId' => $item['call_id'], 'name' => $item['name'], 'arguments' => is_array($decoded) ? $decoded : []];
            } elseif ($type === 'message') {
                $text = OpenAi::outputText(['output' => [$item]]);
                if ($text !== null) {
                    $items[] = ['role' => 'assistant', 'content' => mb_strcut($text, 0, self::MAX_OUTPUT, 'UTF-8')];
                    $said = $text;
                }
            }
        }
        if ($calls !== []) {
            return ['items' => $items, 'calls' => $calls, 'reply' => null, 'passages' => []];
        }
        if ($said === null) {
            throw new AiFailure('request_failed', 'Empty answer in the conversation');
        }
        $trimmed = trim($said);
        $decoded = json_decode($trimmed, true);
        if (!is_array($decoded) && (($response['status'] ?? null) === 'incomplete' || str_starts_with($trimmed, '{'))) {
            throw new AiFailure('request_failed', 'The answer in the conversation was cut off');
        }
        $reply = is_array($decoded) && is_string($decoded['reply'] ?? null) ? trim($decoded['reply']) : $trimmed;
        $passages = [];
        foreach (is_array($decoded['passages'] ?? null) ? array_slice($decoded['passages'], 0, 3) : [] as $passage) {
            if (is_array($passage) && is_int($passage['section'] ?? null) && is_string($passage['quote'] ?? null) && trim($passage['quote']) !== '') {
                $passages[] = ['section' => $passage['section'], 'quote' => mb_substr(trim($passage['quote']), 0, 300),
                    'label' => mb_substr(trim(is_string($passage['label'] ?? null) ? $passage['label'] : ''), 0, 120)];
            }
        }
        if ($reply === '') {
            throw new AiFailure('request_failed', 'Empty answer in the conversation');
        }
        $reply = mb_strcut(mb_substr($reply, 0, 8000), 0, self::MAX_OUTPUT, 'UTF-8');
        return ['items' => $items, 'calls' => [], 'reply' => $reply, 'passages' => $passages];
    }

    /**
     * The voice conversation's session: the model and voice chosen, the
     * language to speak, the book and where the reader is, and the same
     * tools, which the page runs as it does in the written conversation.
     *
     * @param array{title: string, authors: list<string>, language: ?string, series: ?string} $book
     * @param array{section: int, title: string, percent: int, readTo: int} $at
     * @param list<array{who: string, text: string}> $recent the written conversation's last exchanges
     */
    public static function voiceSession(array $book, int $sections, string $model, string $voice, string $language, ?string $transcribe,
        array $at, bool $wholeBook, ?string $quote, array $recent): array
    {
        $input = ['turn_detection' => ['type' => 'semantic_vad']];
        if ($transcribe !== null) {
            $input['transcription'] = ['model' => $transcribe];
        }
        return [
            'type' => 'realtime',
            'model' => $model,
            'instructions' => self::voiceInstructions($book, $sections, $language, $at, $wholeBook, $quote, $recent),
            'audio' => ['input' => $input, 'output' => ['voice' => $voice]],
            'tools' => array_map(static fn (array $tool): array => ['type' => 'function'] + $tool, self::voiceTools()),
            'tool_choice' => 'auto',
        ];
    }

    /**
     * The same conversation with Gemini's Live API: the setup locked in the
     * token the page connects with (Gemini::liveToken). $locale is the
     * language's code where the Live API takes one (its accent), or null.
     *
     * @param array{title: string, authors: list<string>, language: ?string, series: ?string} $book
     * @param array{section: int, title: string, percent: int, readTo: int} $at
     * @param list<array{who: string, text: string}> $recent
     */
    public static function liveSetup(array $book, int $sections, string $model, string $voice, string $language, ?string $locale,
        array $at, bool $wholeBook, ?string $quote, array $recent): array
    {
        $blocking = GeminiModels::waitsForTools($model);
        $speech = ['voiceConfig' => ['prebuiltVoiceConfig' => ['voiceName' => $voice]]] + ($locale === null ? [] : ['languageCode' => $locale]);
        return [
            'model' => 'models/' . $model,
            'generationConfig' => ['responseModalities' => ['AUDIO'], 'speechConfig' => $speech],
            'systemInstruction' => ['parts' => [['text' => self::voiceInstructions($book, $sections, $language, $at, $wholeBook, $quote, $recent)]]],
            'tools' => [['functionDeclarations' => array_map(static fn (array $tool): array => [
                'name' => $tool['name'],
                'description' => $tool['description'],
                'parametersJsonSchema' => $tool['parameters'],
                // The model waits for what the book says before it goes on, as it does with OpenAI.
            ] + ($blocking ? ['behavior' => 'BLOCKING'] : []), self::voiceTools())]],
            'inputAudioTranscription' => new \stdClass(),
            'outputAudioTranscription' => new \stdClass(),
            // A long conversation keeps going: what was said long ago is summed up.
            'contextWindowCompression' => ['slidingWindow' => new \stdClass()],
        ];
    }

    /** The voice conversation's instructions: how to talk, the book, where the reader is, what was said in writing. */
    private static function voiceInstructions(array $book, int $sections, string $language, array $at, bool $wholeBook, ?string $quote, array $recent): string
    {
        $instructions = str_replace('LANGUAGE', $language, self::VOICE_INSTRUCTIONS)
            . "\n" . self::about($book, $sections)
            . "\nThe reader is in section " . $at['section'] . ($at['title'] !== '' ? ', "' . $at['title'] . '"' : '') . ', ' . $at['percent'] . '% into the book.'
            . ($wholeBook ? ' They want to talk about the whole book: you may look at all of it.'
                : ' They have read up to section ' . max($at['readTo'], $at['section']) . ' and the tools see only that far. ' . self::SPOILERS
                    . ' If the reader says they changed this, follow the newest.')
            . ($quote !== null && $quote !== '' ? "\nThey selected this passage to ask about: \"" . $quote . '"' : '');
        if ($recent !== []) {
            $instructions .= "\nWhat was said before, in writing:";
            foreach ($recent as $line) {
                $instructions .= "\n" . ($line['who'] === 'me' ? 'Reader: ' : 'You: ') . $line['text'];
            }
        }
        return $instructions;
    }

    /** The tools of a spoken conversation, without strict schemas: the arguments that may be left out are optional. @return list<array{name: string, description: string, parameters: array}> */
    private static function voiceTools(): array
    {
        return array_map(static function (array $tool): array {
            $parameters = $tool['parameters'];
            $parameters['required'] = array_values(array_filter($parameters['required'],
                static fn (string $name): bool => !is_array($parameters['properties'][$name]['type'] ?? null)));
            foreach ($parameters['properties'] as $name => $property) {
                if (is_array($property['type'] ?? null)) {
                    $parameters['properties'][$name]['type'] = $property['type'][0];
                }
            }
            return ['name' => $tool['name'], 'description' => $tool['description'], 'parameters' => $parameters];
        }, self::tools());
    }

    /** The book, as the model is told about it. */
    private static function about(array $book, int $sections): string
    {
        return 'The book: "' . $book['title'] . '"' . ($book['authors'] !== [] ? ' by ' . implode(', ', $book['authors']) : '') . '.'
            . ($book['series'] !== null ? ' Series: ' . $book['series'] . '.' : '')
            . ($book['language'] !== null ? ' Language: ' . $book['language'] . '.' : '')
            . ' It has ' . $sections . ' sections, numbered from 1 in reading order; a section is usually a chapter.';
    }

    /** The tools the reader runs: strict, so every argument is there (null when not given). */
    private static function tools(): array
    {
        $tool = static fn (string $name, string $description, array $properties): array => [
            'type' => 'function',
            'name' => $name,
            'description' => $description,
            'strict' => true,
            'parameters' => ['type' => 'object', 'additionalProperties' => false, 'properties' => $properties === [] ? new \stdClass() : $properties, 'required' => array_keys($properties)],
        ];
        return [
            $tool('search_book', 'Finds a word, name or phrase in the book, ignoring case and accents, up to the reading limit. Answers how many matches there are and up to 20 of them, in reading order, each with its section, the chapter\'s title and the text around it.', [
                'query' => ['type' => 'string', 'description' => 'A word, a name or a few words.'],
                'section' => ['type' => ['integer', 'null'], 'description' => 'Only this section, or null for the whole book.'],
            ]),
            $tool('read_section', 'Reads the text of a section of the book, up to the reading limit: at most 8000 characters at a time, from the start of the section or from "start". Answers where the text ends, to read on.', [
                'section' => ['type' => 'integer', 'description' => 'The section\'s number, from 1.'],
                'start' => ['type' => ['integer', 'null'], 'description' => 'The character to start at, or null for the start of the section.'],
            ]),
            $tool('table_of_contents', 'Lists the book\'s sections with their titles, up to the reading limit.', []),
        ];
    }

    public static function cacheKey(string $bookId): string
    {
        return 'foliore_book_chat_' . substr(hash('sha256', $bookId), 0, 16);
    }
}

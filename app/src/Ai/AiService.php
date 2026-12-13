<?php

declare(strict_types=1);

namespace Foliore\Ai;

use Foliore\Epub\CoverImage;
use Foliore\Epub\EpubParser;
use Foliore\Metadata\Fields;

/**
 * The app's AI features with an OpenAI API key (OpenAiApiService): a preview
 * of a book's details checked on the web, covers found on the web, and new
 * covers drawn in two styles. The instructions and answer formats are the
 * app's, so both give the same kind of results. With an Anthropic or a
 * Google key, Claude or Gemini can write the text instead (the details, the
 * research and prompts of the covers, their review) from the same
 * instructions; the covers are drawn by OpenAI or by Gemini.
 */
final class AiService
{
    public const MAX_FOUND_COVERS = 6;
    public const MIN_COVER_WIDTH = 240;
    public const MIN_COVER_HEIGHT = 340;

    private const METADATA_INSTRUCTIONS = <<<'TEXT'
        You help Foliore prepare clean EPUB metadata.
        Return only JSON matching the schema.
        Do not invent bibliographic facts. When a fact cannot be verified, keep the current value if it is plausible, cleaned to the standard below, or return null.
        The description/about field is an original back-cover text, written as if by the book's own author: in the author's voice, diction, rhythm and register, so that it reads like the book itself. When a passage of the book is given, take the voice from it; otherwise from what is reliably known of the author's style, or the book's genre and period.
        The passage is only a sample of the voice. Never tell, quote or hint at its events, characters' fates or revelations: it comes from the middle of the book.
        The description/about must be spoiler-free: present the premise, the main characters and what is at stake at the start of the story, and stop there. Do not reveal endings, twists, deaths, secret identities, or late-story revelations.
        Give it room: two paragraphs, three at most when the book has that much to say (a premise with several layers, a wide cast, a nonfiction book with several threads). A slight book can take less, but never pad. Write it as simple HTML, which the EPUB's description holds and reading apps show: each paragraph in its own <p>, <em> for titles of works and foreign words, <strong> only rarely, for a single word that carries the premise; no other tags, no attributes, links, headings or lists. Avoid generic marketing copy, hype, superlatives, rhetorical questions, melodrama, stock phrases such as "a gripping tale" or "invites the reader", and anything cringe or embarrassing.
        Write it yourself. Do not copy or paraphrase publisher blurbs, reviews or summaries found on the web; use the web only to check facts.
        Only when neither the passage nor reliable sources give enough to write a genuinely good description/about, keep the current one or return null rather than vague catalog copy.
        When the current EPUB metadata is incomplete, ambiguous, missing ISBN, or lacks enough context for the about field, use web search to verify public bibliographic facts from reliable sources before filling fields.
        Prefer publisher, author, library, ISBN registry, Open Library, WorldCat, or other reputable book pages.
        Inspect isbn and every identifier. If any identifier is an ISBN-10 or ISBN-13, return it in isbn.
        TEXT;

    private const FIELDS = 'title, subtitle, authors, sortAuthor, language, publisher, publishedDate, description, tags, isbn, seriesName, seriesIndex';

    /** What one book's preview adds for the conversation beside it, to start it: a word on where the details came from. */
    private const METADATA_NOTE = 'note is for the reader, in this language: %s. One or two short sentences, in plain words: where the details came from, and anything that could not be verified or was left as it was.';

    /**
     * How the conversation beside a book's preview answers the reader: a
     * change comes back as the whole preview again, and a question or an
     * unclear request as a reply alone.
     */
    private const METADATA_CHAT_INSTRUCTIONS = <<<'TEXT'
        You filled in this book's details for the reader, and now talk with them about it in a conversation beside the preview. Answer in the reader's language, given below, briefly and plainly: one to three short sentences, no lists unless asked.
        When the reader asks for a change, or what they say shows a field is wrong, return in preview every field as it should now be: the whole object, with the fields you did not change exactly as in your last preview. Say in reply what you changed.
        When the reader only asks something, answer it and return preview as null. When a request is ambiguous, ask one short question and return preview as null.
        Every field still follows the standard above. Search the web only to check a fact the reader asks about or a change depends on.
        TEXT;

    /**
     * How several books filled in one request stay alike: one voice, one way
     * of writing what they share, and no spoilers from one volume in another.
     */
    private const BATCH_INSTRUCTIONS = <<<'TEXT'
        You receive several books at once. Fill in each of them, and return one entry per book with its id exactly as given.
        Treat them as one set. Books of the same series, or by the same author in the same edition line, must be written the same way: the identical series name and author spelling, consecutive series numbers, the same title pattern, the same publisher form, a shared tag vocabulary (the same genre tags across a series; subject tags only differ when a book's central topic does), and About texts with the same voice, person, tense and a comparable length.
        The About of a later volume must not reveal how earlier volumes end.
        One web search about a series can serve all of its books; search again only for what is still unverified.
        TEXT;

    /** The research for the cover that a book filled in brings with it, so the covers do not search for it again. */
    private const BATCH_BRIEF = 'For each book asked to be researched for its cover, also return brief: what you learned of the book, for the designer who will draw its cover, in English, 6 to 10 short lines:';

    /**
     * How the conversation beside a batch's previews answers the reader: the
     * books a change touches come back whole, by their number, and a
     * question or an unclear request gets a reply alone.
     */
    private const BATCH_CHAT_INSTRUCTIONS = <<<'TEXT'
        You filled in these books' details for the reader, and now talk with them about it in a conversation beside the previews. Answer in the reader's language, given below, briefly and plainly: one to three short sentences, no lists unless asked.
        When the reader asks for a change, or what they say shows a field is wrong, return in books every book whose preview changes, by its number, with every field as it should now be: the whole object, with the fields you did not change exactly as in that book's last preview. Leave out the books that do not change. Say in reply what you changed.
        When the reader only asks something, answer it and return books as an empty list. When a request is ambiguous, ask one short question and return books as an empty list.
        Every field still follows the standard above, and the books stay alike as above. Search the web only to check a fact the reader asks about or a change depends on.
        TEXT;
    /**
     * How the conversation about the whole library answers the reader: from
     * one line per book (no text of the books), asking for a book's whole
     * details when it needs them, and proposing changes the reader applies.
     */
    private const LIBRARY_CHAT_INSTRUCTIONS = <<<'TEXT'
        You are the reader's librarian in Foliore, their ebook library, and talk with them about the whole library: questions about the books, their reading and their taste, recommendations, and changes to the books' details.
        Return only JSON matching the schema. Answer in the reader's language, given below, plainly and briefly; use a short list only when it helps (several books, steps). Never mention book numbers to the reader: name the books by title.
        The library is given as one line per book, each starting with its number (#12). A line has what is filled in: title, subtitle, authors, series and number, year of first publication, publisher, language, tags, "no isbn" and "no about" when they are missing, the reader's rating (1 to 5 stars), "read" with the day they finished it, "reading" with how far they are, or "abandoned" (started and left) with how far they got, and when the book was added. The books' text and their About texts are not in it.
        books lists the numbers of the books your reply is about, in the order you mention them, at most 24: the reader sees their covers below your words. An empty list when the reply is about no book in particular.
        lookup asks for the whole details of some books (their About texts, ISBN and every field), at most 40 numbers, when the answer needs more than their lines say: then reply is empty, books and changes are empty lists, and the details come in the next message. Ask only for what you need, all at once. Otherwise lookup is an empty list.
        changes proposes new values for books' details when the reader asks for a change, a review or a correction (for example "check every publication year"): one entry per book and field, with the book's number, the field, and the new value. Nothing is saved until the reader applies them, so propose every change the request calls for, at most 400, and leave out the fields that stay as they are. For authors and tags give the whole new list in values and value as null; for every other field give the new text in value (or null to clear it) and values as null; seriesIndex as a number written as text, such as "2" or "2.5". description is the About text: write one only when the reader asks for it, as simple HTML in <p> paragraphs, spoiler-free and in your own words, never copied from the web. Say in reply what you propose and why, briefly; the reader sees each change listed below it.
        When the reader only asks or talks, answer and return changes as an empty list. When a request is ambiguous, ask one short question.
        Never invent bibliographic facts. Use what you reliably know, and search the web only to verify what you are not sure of (an original publication year, a series order). When a value cannot be verified, leave the field as it is and say so.
        TEXT;

    /**
     * @param OpenAi|null $openAi writes the text when no $writer is given, and draws the covers when no $drawer is; null without an OpenAI key
     * @param Claude|Gemini|null $writer writes the text instead, when Claude or Gemini is chosen for it
     * @param OpenAi|Gemini|null $drawer draws the covers: OpenAI's or Gemini's image model, as chosen; null for $openAi
     */
    public function __construct(private readonly ?OpenAi $openAi, private readonly Claude|Gemini|null $writer = null,
        private readonly OpenAi|Gemini|null $drawer = null)
    {
    }

    /** OpenAI, for what only it does when no other is chosen for it. */
    private function openAi(): OpenAi
    {
        return $this->openAi ?? throw new AiFailure('openai_needed', 'This needs an OpenAI API key.');
    }

    /** What draws the covers: Gemini when chosen for it, or else OpenAI. */
    private function drawer(): OpenAi|Gemini
    {
        return $this->drawer ?? $this->openAi ?? throw new AiFailure('openai_needed', 'Drawing covers needs an OpenAI or a Gemini API key.');
    }

    /** Whether the image model draws any size: GPT Image 2 and later, and Gemini's, which draws close and is cut to the size asked for. */
    private function flexible(): bool
    {
        $drawer = $this->drawer();
        return $drawer instanceof Gemini || AiModels::anySize($drawer->imageModel);
    }

    /** The size a new cover is drawn at, and the proportions drawn: those chosen, or 2:3 when the image model does not draw them. @return array{0: int, 1: int, 2: string} */
    private function coverSize(string $ratio): array
    {
        $ratio = CoverDesign::ratio($ratio);
        if ($this->drawer() instanceof Gemini && !Gemini::drawsRatio($ratio)) {
            $ratio = CoverDesign::DEFAULT_RATIO;
        }
        return ImageSizes::cover($ratio, $this->flexible());
    }

    /** Plan line breaks on the canvas the selected provider can actually draw, also allowing text-only planning. */
    private function layoutFormat(string $ratio): string
    {
        $format = $this->drawer === null && $this->openAi === null ? CoverDesign::ratio($ratio) : $this->coverSize($ratio)[2];
        return 'Compose the words and image for this canvas. ' . CoverDesign::ratioLine($format);
    }

    /**
     * Draws with OpenAI's input_fidelity, and again without it when the
     * image model refuses it; Gemini's have none.
     *
     * @param \Closure(array<string, string>): string $draw
     */
    private function withFidelity(\Closure $draw, string $fidelity): string
    {
        if (!$this->drawer() instanceof OpenAi) {
            return $draw([]);
        }
        try {
            return $draw(['input_fidelity' => $fidelity]);
        } catch (AiFailure $failure) {
            if ($failure->reason !== 'request_failed') {
                throw $failure;
            }
            // An image model without input_fidelity refuses the parameter.
            error_log('[Foliore] AI image again without input_fidelity: ' . ($failure->detail ?? ''));
            return $draw([]);
        }
    }

    /**
     * A text request, written for OpenAI's Responses API, answered by the
     * provider chosen for it: Claude, Gemini, or OpenAI.
     *
     * @throws AiFailure
     */
    private function text(array $body): array
    {
        return $this->writer !== null ? $this->writer->response($body) : $this->openAi()->response($body);
    }

    /**
     * Google's search suggestions of the answers Gemini gave since they were
     * last read: its terms ask that they are shown with what it found.
     *
     * @return list<string>
     */
    public function suggestions(): array
    {
        return $this->writer instanceof Gemini ? array_slice($this->writer->suggestions(), 0, 5) : [];
    }

    /**
     * The book's details as the AI fills and corrects them, from the editor's
     * draft (Fields::sanitize); nothing is saved. $textLanguage is the
     * language for tags and the About text, null for the book's own.
     *
     * @param list<string> $libraryTags
     * @throws AiFailure
     */
    public function metadataPreview(array $draft, string $prompt, ?string $textLanguage = null, array $libraryTags = [], ?string $sample = null, array $references = [],
        ?string $noteLanguage = null): array
    {
        $instructions = self::METADATA_INSTRUCTIONS . "\n" . MetadataStandard::instructions($textLanguage, $libraryTags)
            . "\nAnswer with a single JSON object with these keys: " . self::FIELDS . ($noteLanguage === null ? '' : ', note') . '.'
            . ($noteLanguage === null ? '' : "\n" . sprintf(self::METADATA_NOTE, $noteLanguage));
        $user = self::metadataUser($draft, $prompt, $sample, $references);
        $schema = self::metadataSchema();
        if ($noteLanguage !== null) {
            $schema['properties']['note'] = ['type' => 'string'];
            $schema['required'][] = 'note';
        }
        $answer = $this->text(self::responsesBody($instructions, $user, 'foliore_metadata', $schema));
        $payload = self::payload($answer);
        if ($payload === null || !is_string($payload['title'] ?? null)) {
            throw new AiFailure('request_failed', 'Empty metadata response');
        }
        $preview = MetadataStandard::standardize(self::preview($payload, $draft), $libraryTags);
        if ($noteLanguage !== null) {
            $preview['note'] = is_string($payload['note'] ?? null) ? trim(mb_substr($payload['note'], 0, 600)) : '';
        }
        return $preview;
    }

    /** What a book's details are filled in from: the request, the book as the editor has it, a passage of it and the books chosen as its style. */
    private static function metadataUser(array $draft, string $prompt, ?string $sample, array $references): string
    {
        return $prompt . "\n\nCurrent EPUB metadata:\n" . self::describe($draft) . self::sample($sample) . self::styleReferences($references);
    }

    /**
     * The conversation beside a book's preview: the reader's newest message,
     * answered with the book as the editor has it and every preview, message
     * and answer so far, in the order they came. Each request starts as the
     * one before it did, so OpenAI reads all of it but the newest part from
     * its prompt cache. Nothing is saved: a new preview is shown, and the
     * reader applies it.
     *
     * @param list<array{kind: string, text?: string, preview?: ?array, note?: string}> $log preview (the AI's, with its note), user and assistant entries, ending with the reader's message
     * @return array{reply: string, preview: ?array}
     * @throws AiFailure
     */
    public function metadataChat(array $draft, string $prompt, ?string $textLanguage, array $libraryTags, ?string $sample, array $references, array $log, string $language): array
    {
        $instructions = self::METADATA_INSTRUCTIONS . "\n" . MetadataStandard::instructions($textLanguage, $libraryTags) . "\n" . self::METADATA_CHAT_INSTRUCTIONS;
        $input = [['role' => 'user', 'content' => [['type' => 'input_text',
            'text' => self::metadataUser($draft, $prompt, $sample, $references) . "\nThe reader's language: " . $language . ".\n"]]]];
        $said = static fn (string $reply, ?array $preview): string => json_encode(['reply' => $reply, 'preview' => $preview === null ? null : self::chatPreview($preview)],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach ($log as $index => $entry) {
            if ($entry['kind'] === 'preview') {
                if ($index > 0) {
                    $input[] = ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'The reader asked for a new preview from the start.']]];
                }
                $input[] = ['role' => 'assistant', 'content' => $said($entry['note'], $entry['preview'])];
            } elseif ($entry['kind'] === 'assistant') {
                $input[] = ['role' => 'assistant', 'content' => $said($entry['text'], $entry['preview'])];
            } else {
                $input[] = ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => $entry['text']]]];
            }
        }
        $body = self::responsesBody($instructions, '', 'foliore_metadata_chat', [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => ['reply' => ['type' => 'string'], 'preview' => ['anyOf' => [self::metadataSchema(), ['type' => 'null']]]],
            'required' => ['reply', 'preview'],
        ]);
        $body['input'] = $input;
        $payload = self::payload($this->text($body));
        $reply = is_string($payload['reply'] ?? null) ? trim(mb_substr($payload['reply'], 0, 2000)) : '';
        $changed = is_array($payload['preview'] ?? null) && is_string($payload['preview']['title'] ?? null)
            ? MetadataStandard::standardize(self::preview($payload['preview'], $draft), $libraryTags) : null;
        if ($reply === '' && $changed === null) {
            throw new AiFailure('request_failed', 'Empty answer in the conversation');
        }
        return ['reply' => $reply, 'preview' => $changed];
    }

    /**
     * One step of the conversation about a book in the reader (BookChat):
     * the calls of tools the browser runs, or the answer.
     *
     * @param array{title: string, authors: list<string>, language: ?string, series: ?string} $book
     * @param list<array> $history the conversation so far, ending with the new message or the tools' answers
     */
    public function bookChat(array $book, int $sections, array $history, string $cacheKey): array
    {
        $answerNow = BookChat::callsSinceMessage($history) >= BookChat::MAX_CALLS;
        if ($this->writer instanceof Gemini) {
            return BookChat::answer($this->writer->response(BookChat::body($book, $sections, BookChat::forProvider($history, 'gemini'), $answerNow, false)));
        }
        $body = BookChat::body($book, $sections, BookChat::forProvider($history, 'openai'), $answerNow, AiModels::reasons($this->openAi()->textModel));
        return BookChat::answer($this->openAi()->response($body + ['prompt_cache_key' => $cacheKey]));
    }

    /** A preview as the conversation sends it back: the answer's fields, in the schema's order. */
    private static function chatPreview(array $preview): array
    {
        $clean = Fields::sanitize($preview);
        return [
            'title' => $clean['title'], 'subtitle' => $clean['subtitle'], 'authors' => $clean['authors'], 'sortAuthor' => $clean['sortAuthor'],
            'language' => $clean['language'], 'publisher' => $clean['publisher'], 'publishedDate' => $clean['publishedDate'],
            'description' => $clean['description'], 'tags' => $clean['tags'], 'isbn' => $clean['isbn'],
            'seriesName' => $clean['seriesName'], 'seriesIndex' => $clean['seriesIndex'],
        ];
    }

    /**
     * Several books filled in by one request, so they come out alike: the
     * books of a series get the same series name, title pattern, tags and
     * voice. $examples are books of the same batch already filled in by an
     * earlier request, for the style to carry on.
     *
     * @param array<string, array> $drafts the books' current metadata by id
     * @param list<string> $libraryTags
     * @param list<array> $examples
     * @param array<string, string> $samples a passage of each book, by id, for the author's voice
     * @param list<array> $references books of the library the reader chose as the style to keep
     * @param array<string, ?string> $research the research on each book for its cover, by id, when it is asked for: what is known
     *     already goes with the book, and a book with none comes back with it ($briefs), so it is searched for once
     * @param array<string, string> $briefs filled in with the research each book of $research came back with
     * @return array<string, array> the preview of each book the answer covered, by id
     * @throws AiFailure
     */
    public function metadataBatchPreview(array $drafts, string $prompt, ?string $textLanguage, array $libraryTags, array $examples = [], array $samples = [], array $references = [],
        array $research = [], ?array &$briefs = null): array
    {
        $researching = in_array(null, $research, true);
        $instructions = self::METADATA_INSTRUCTIONS . "\n" . MetadataStandard::instructions($textLanguage, $libraryTags)
            . "\n" . self::BATCH_INSTRUCTIONS . "\n"
            . ($researching ? self::BATCH_BRIEF . "\n" . CoverDesign::BRIEF_POINTS . "\nReturn brief as null for the other books.\n" : '')
            . 'Answer with a single JSON object: {"books":[{"id":"...", ' . self::FIELDS . ($researching ? ', brief' : '') . '}]}, one entry per book.';
        $parts = [$prompt, '', 'Fill in these ' . count($drafts) . ' books together.'];
        $number = 0;
        foreach ($drafts as $id => $draft) {
            $number++;
            $parts[] = '';
            $parts[] = "Book $number (id: $id)";
            $parts[] = rtrim(self::describe($draft) . self::sample($samples[$id] ?? null));
            if (is_string($research[$id] ?? null)) {
                $parts[] = "What earlier research on the web found about this book, for its cover (context only: still check bibliographic facts):\n" . $research[$id];
            } elseif (array_key_exists($id, $research)) {
                $parts[] = 'Research this book for its cover too (brief).';
            }
        }
        if ($examples !== []) {
            $parts[] = '';
            $parts[] = 'Books of this batch already filled in by an earlier request. Follow their style, and write what they share in the same way:';
            foreach ($examples as $example) {
                $parts[] = '- ' . self::summarize($example);
            }
        }
        if ($references !== []) {
            $parts[] = rtrim(self::styleReferences($references));
        }
        $answer = $this->text(self::responsesBody($instructions, implode("\n", $parts) . "\n", 'foliore_metadata_batch', self::batchSchema($researching)));
        $payload = self::payload($answer);
        if ($payload === null || !is_array($payload['books'] ?? null)) {
            throw new AiFailure('request_failed', 'Empty metadata response');
        }
        $previews = [];
        $briefs = [];
        foreach ($payload['books'] as $entry) {
            $id = is_array($entry) && is_string($entry['id'] ?? null) ? trim($entry['id']) : '';
            if (!isset($drafts[$id]) || isset($previews[$id]) || !is_string($entry['title'] ?? null)) {
                continue;
            }
            $previews[$id] = MetadataStandard::standardize(self::preview($entry, $drafts[$id]), $libraryTags);
            $brief = is_string($entry['brief'] ?? null) ? trim($entry['brief']) : '';
            if (array_key_exists($id, $research) && $research[$id] === null && $brief !== '') {
                $briefs[$id] = mb_substr($brief, 0, CoverDesign::MAX_BRIEF);
            }
        }
        if ($previews === []) {
            throw new AiFailure('request_failed', 'Empty metadata response');
        }
        return $previews;
    }

    /**
     * The conversation beside a batch's previews: the reader's newest
     * message, answered with every book as it is now and every round of
     * previews, message and answer so far, in the order they came. Each
     * request starts as the one before it did, so OpenAI reads all of it but
     * the newest part from its prompt cache. Nothing is saved.
     *
     * @param array<string, array> $drafts the books' current metadata by id, in the batch's order
     * @param list<array{kind: string, text?: string, books?: array<string, array>}> $log previews (a round the app filled in), user and assistant entries, ending with the reader's message
     * @return array{reply: string, books: array<string, array>} the preview of each book the answer changed, by id
     * @throws AiFailure
     */
    public function metadataBatchChat(array $drafts, string $prompt, ?string $textLanguage, array $libraryTags, array $references, array $log, string $language): array
    {
        $instructions = self::METADATA_INSTRUCTIONS . "\n" . MetadataStandard::instructions($textLanguage, $libraryTags)
            . "\n" . self::BATCH_INSTRUCTIONS . "\n" . self::BATCH_CHAT_INSTRUCTIONS;
        $numbers = array_flip(array_keys($drafts));
        $parts = [$prompt, '', 'The ' . count($drafts) . ' books of this batch, as they are now:'];
        foreach (array_keys($drafts) as $index => $id) {
            $parts[] = '';
            $parts[] = 'Book ' . ($index + 1);
            $parts[] = rtrim(self::describe($drafts[$id]));
        }
        if ($references !== []) {
            $parts[] = rtrim(self::styleReferences($references));
        }
        $parts[] = '';
        $parts[] = "The reader's language: " . $language . '.';
        $input = [['role' => 'user', 'content' => [['type' => 'input_text', 'text' => implode("\n", $parts) . "\n"]]]];
        $said = static function (string $reply, array $books) use ($numbers): string {
            $list = [];
            foreach ($books as $id => $preview) {
                if (isset($numbers[$id])) {
                    $list[] = ['book' => $numbers[$id] + 1, 'preview' => self::chatPreview($preview)];
                }
            }
            return json_encode(['reply' => $reply, 'books' => $list], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        };
        foreach ($log as $index => $entry) {
            if ($entry['kind'] === 'previews') {
                if ($index > 0) {
                    $input[] = ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'The reader asked for these books to be filled in again from the start.']]];
                }
                $input[] = ['role' => 'assistant', 'content' => $said('', $entry['books'])];
            } elseif ($entry['kind'] === 'assistant') {
                $input[] = ['role' => 'assistant', 'content' => $said($entry['text'], $entry['books'])];
            } else {
                $input[] = ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => $entry['text']]]];
            }
        }
        $body = self::responsesBody($instructions, '', 'foliore_metadata_batch_chat', [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'reply' => ['type' => 'string'],
                'books' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => ['book' => ['type' => 'integer'], 'preview' => self::metadataSchema()],
                    'required' => ['book', 'preview'],
                ]],
            ],
            'required' => ['reply', 'books'],
        ]);
        $body['input'] = $input;
        $payload = self::payload($this->text($body));
        $reply = is_string($payload['reply'] ?? null) ? trim(mb_substr($payload['reply'], 0, 2000)) : '';
        $ids = array_keys($drafts);
        $changed = [];
        foreach (is_array($payload['books'] ?? null) ? $payload['books'] : [] as $entry) {
            $number = is_array($entry) && is_int($entry['book'] ?? null) ? $entry['book'] : 0;
            $id = $ids[$number - 1] ?? null;
            if ($id === null || isset($changed[$id]) || !is_array($entry['preview'] ?? null) || !is_string($entry['preview']['title'] ?? null)) {
                continue;
            }
            $changed[$id] = MetadataStandard::standardize(self::preview($entry['preview'], $drafts[$id]), $libraryTags);
        }
        if ($reply === '' && $changed === []) {
            throw new AiFailure('request_failed', 'Empty answer in the conversation');
        }
        return ['reply' => $reply, 'books' => $changed];
    }

    /**
     * The conversation about the whole library: the reader's newest message,
     * answered with one line per book ($catalog, LibraryCatalog) and the
     * conversation so far, in the order it came; the details of the books the
     * AI asked for go where it asked for them. The library comes first and
     * changes only when a book does, so most of each request is read from
     * the prompt cache. Nothing is saved: the reader applies the changes.
     *
     * @param list<array{kind: string, text?: string, books?: list<int>, changes?: list<array>, applied?: ?string, details?: string}> $log
     *        user, assistant (with the numbers it showed, the changes it proposed and what the reader did with them) and look entries
     *        (the numbers asked for, and their details), ending with the reader's message or the details asked for
     * @param bool $final the AI has looked up books for this message enough times: it answers now
     * @return array{reply: string, books: list<int>, changes: list<array{book: int, field: string, value: mixed}>, lookup: list<int>}
     * @throws AiFailure
     */
    public function libraryChat(string $catalog, int $count, array $log, string $language, ?string $textLanguage, array $libraryTags, bool $final): array
    {
        $instructions = self::LIBRARY_CHAT_INSTRUCTIONS . "\n" . MetadataStandard::instructions($textLanguage, $libraryTags, false);
        $intro = 'The library: ' . $count . ' books, one line each.' . "\n\n" . $catalog . "\n\nThe reader's language: " . $language . '.';
        $input = [['role' => 'user', 'content' => [['type' => 'input_text', 'text' => $intro . "\n"]]]];
        $said = static fn (string $reply, array $books, array $changes, array $lookup): string => json_encode(
            ['reply' => $reply, 'books' => $books, 'changes' => $changes, 'lookup' => $lookup], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach ($log as $entry) {
            if ($entry['kind'] === 'user') {
                $input[] = ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => $entry['text']]]];
            } elseif ($entry['kind'] === 'look') {
                $input[] = ['role' => 'assistant', 'content' => $said('', [], [], $entry['books'])];
                $input[] = ['role' => 'user', 'content' => [['type' => 'input_text',
                    'text' => "The whole details of the books you asked for:\n" . ($entry['details'] !== '' ? $entry['details'] : '(none of them is in the library any more)')]]];
            } else {
                $input[] = ['role' => 'assistant', 'content' => $said($entry['text'], $entry['books'], $entry['changes'], [])];
                if (($entry['applied'] ?? null) !== null) {
                    $input[] = ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => '(' . $entry['applied'] . ')']]];
                }
            }
        }
        if ($final) {
            $input[] = ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => '(Answer now with what you have: lookup must be an empty list.)']]];
        }
        $fields = ['title', 'subtitle', 'authors', 'sortAuthor', 'seriesName', 'seriesIndex', 'language', 'publisher', 'publishedDate', 'description', 'tags', 'isbn'];
        $numbers = ['type' => 'array', 'items' => ['type' => 'integer']];
        $body = self::responsesBody($instructions, '', 'foliore_library_chat', [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'reply' => ['type' => 'string'],
                'books' => $numbers,
                'changes' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'book' => ['type' => 'integer'],
                        'field' => ['type' => 'string', 'enum' => $fields],
                        'value' => ['type' => ['string', 'null']],
                        'values' => ['anyOf' => [['type' => 'array', 'items' => ['type' => 'string']], ['type' => 'null']]],
                    ],
                    'required' => ['book', 'field', 'value', 'values'],
                ]],
                'lookup' => $numbers,
            ],
            'required' => ['reply', 'books', 'changes', 'lookup'],
        ]);
        $body['input'] = $input;
        $payload = self::payload($this->text($body));
        if ($payload === null) {
            throw new AiFailure('request_failed', 'Empty answer in the conversation');
        }
        $ints = static fn (mixed $list, int $max): array => array_slice(array_values(array_unique(array_filter(is_array($list) ? $list : [], 'is_int'))), 0, $max);
        $changes = [];
        foreach (is_array($payload['changes'] ?? null) ? $payload['changes'] : [] as $change) {
            if (!is_array($change) || !is_int($change['book'] ?? null) || !in_array($change['field'] ?? null, $fields, true)) {
                continue;
            }
            $list = in_array($change['field'], ['authors', 'tags'], true);
            $value = $list ? (is_array($change['values'] ?? null) ? array_values(array_filter($change['values'], 'is_string')) : (is_string($change['value'] ?? null) ? [$change['value']] : []))
                : (is_string($change['value'] ?? null) ? $change['value'] : null);
            $changes[] = ['book' => $change['book'], 'field' => $change['field'], 'value' => $value];
        }
        $reply = is_string($payload['reply'] ?? null) ? trim(mb_substr($payload['reply'], 0, 8000)) : '';
        $lookup = $final ? [] : $ints($payload['lookup'] ?? null, LibraryCatalog::MAX_LOOKUP);
        if ($reply === '' && $changes === [] && $lookup === []) {
            throw new AiFailure('request_failed', 'Empty answer in the conversation');
        }
        return ['reply' => $reply, 'books' => $ints($payload['books'] ?? null, 24), 'changes' => array_slice($changes, 0, 400), 'lookup' => $lookup];
    }

    /** The passage of the book for the author's voice, after its metadata. */
    private static function sample(?string $sample): string
    {
        if ($sample === null || trim($sample) === '') {
            return '';
        }
        return "Passage from the middle of the book, only as a sample of the author's voice (never tell its events):\n\"\"\"\n"
            . trim($sample) . "\n\"\"\"\n";
    }

    /**
     * Books already in the library that the reader chose as the style to
     * keep (the series' earlier volumes, the author's other books): the way
     * they are written, never their facts.
     *
     * @param list<array> $references Fields::sanitize of each book
     */
    private static function styleReferences(array $references): string
    {
        if ($references === []) {
            return '';
        }
        $lines = ['', 'Books already in the reader\'s library, chosen by the reader as the style to keep (other books of the same series or by the same author). '
            . 'Write this book the way they are written: when it belongs to their series, the series name exactly as they write it, continuing their numbering (never give it a series it is not in); the same pattern for the title and subtitle; '
            . 'the same form of the authors\' names, the sort author and the publisher; the same tags, in the same language, where they fit this book; '
            . 'and an About of the same voice, person, tense and length. Take only their style: their facts and stories belong to them.'];
        foreach ($references as $reference) {
            $lines[] = '- ' . self::summarize($reference);
        }
        return implode("\n", $lines) . "\n";
    }

    /** How a cover is redrawn at a better quality without changing it. */
    public const ENHANCE_INSTRUCTIONS = <<<'TEXT'
        Recreate this exact book cover as a clean, sharp, high-resolution original, as if it came from the publisher's print file.
        Keep everything exactly as it is: every word and letter, the typefaces, the layout and positions, the illustration or photograph, the colours and the proportions. Do not add, remove, move, restyle or translate anything.
        Only restore the quality: remove blur, noise, compression artifacts, moiré and scanning defects, straighten and flatten a scanned cover, and render the lettering crisply.
        TEXT;

    /**
     * The book's own cover changed as the reader asks, and nothing else
     * (touchUpCover, with something asked): the same cover, made clean.
     */
    public const EDIT_INSTRUCTIONS = <<<'TEXT'
        This is a book's current cover. Make the change the reader asks for below, and only that change. Keep everything else exactly as it is: the artwork and its style, medium and finish, the composition and the positions of every element, the typefaces and the lettering, the colours and the proportions, so it is plainly the same cover.
        Whatever the change brings in (an element, a background, a colour, a word) is drawn in the cover's own style, medium, lighting and finish, so it looks as if it had always been part of it. Words keep the cover's typefaces unless the reader asks for others, and are spelled correctly.
        Render the result clean and sharp, as a flat, print-ready front cover filling the whole image: no blur, noise, compression artifacts or scanning defects.
        TEXT;

    /** Whether what the reader asks of a cover redrawn from the book's own keeps its look (keepsLook). */
    public const KEEPS_LOOK_INSTRUCTIONS = <<<'TEXT'
        A book's cover is about to be redrawn from the cover the book has, as the reader asks below, in any language. Decide how.
        keepLook is true when the reader wants this same cover changed: the same artwork in the same style, with what they ask changed in it, small or large. That is any change to what the cover shows or says, made in its own style: sharper or cleaner; an element, figure, object, background, sky or setting added, removed, replaced, moved or resized; another colour, light or time of day for the scene or for an element; the title, the author's name or other words changed, moved, resized, recoloured, added or taken off; a logo, price, sticker, tagline, quote or stain taken off; a misspelling fixed.
        keepLook is false only when the reader asks to redraw the whole cover in another look: another art style, medium or rendering (as a watercolour, a photograph, an oil painting, a woodcut, anime, art deco, minimalist), another era's look, or a cover "like" other covers or artists.
        When unsure, keepLook is true.
        Answer with a JSON object.
        TEXT;

    /**
     * The resolutions the cover can be redrawn at with the image model in
     * use (ImageSizes::enhance), in its own proportions, or in those chosen
     * when they are not close to its own (ImageSizes::keepsProportions).
     *
     * @return list<array{scale: string, width: ?int, height: ?int, kind: ?string, unavailable: ?string}>
     */
    public function enhanceSizes(string $image, string $ratio = CoverDesign::DEFAULT_RATIO): array
    {
        [$width, $height] = self::imageSize($image);
        $chosen = CoverDesign::ratioValue($ratio);
        return ImageSizes::redraw($width, $height, ImageSizes::keepsProportions($width, $height, $chosen) ? null : $chosen, $this->flexible());
    }

    /**
     * Whether a cover redrawn from the book's own keeps its look, made
     * better and changed only as asked (touchUpCover), or is drawn anew in
     * another (redrawCover): kept when nothing is asked, when the text model
     * reads what is asked as a change to this cover in its own style, and
     * when it can't read it; a style, covers to follow or images chosen, or
     * a request for another art style, ask for another look.
     *
     * @throws AiFailure when the key or the account can't be used now
     */
    public function keepsLook(array $tags, array $references, array $pasted, ?string $notes, ?array $changes): bool
    {
        if ($tags !== [] || $references !== [] || $pasted !== []) {
            return false;
        }
        $asked = self::askedOf($notes, $changes);
        if ($asked === '') {
            return true;
        }
        $body = self::responsesBody(self::KEEPS_LOOK_INSTRUCTIONS, "The reader asks:\n" . $asked, 'foliore_cover_redraw', [
            'type' => 'object',
            'properties' => ['keepLook' => ['type' => 'boolean']],
            'required' => ['keepLook'],
            'additionalProperties' => false,
        ]);
        unset($body['tools'], $body['tool_choice']);
        try {
            $payload = self::payload($this->text($body));
        } catch (AiFailure $failure) {
            if ($failure->reason !== 'request_failed') {
                throw $failure;
            }
            // Not read: the book's cover is kept, changed as asked.
            return true;
        }
        return ($payload['keepLook'] ?? false) === true;
    }

    /** What the reader asked of a cover redrawn from the book's own: the notes and the conversation's change. */
    private static function askedOf(?string $notes, ?array $changes): string
    {
        $asked = array_filter([trim((string) $notes), trim((string) ($changes['change'] ?? ''))], static fn (string $text): bool => $text !== '');
        return implode("\n", array_unique($asked));
    }

    /** @return array{0: int, 1: int} */
    private static function imageSize(string $image): array
    {
        $size = @getimagesizefromstring($image);
        return $size === false ? [0, 0] : [(int) $size[0], (int) $size[1]];
    }

    /**
     * The book's cover kept as it is, redrawn at a better quality, with only
     * the changes the reader asks for (a price sticker taken off, a figure
     * added, the sky made a night sky, the title larger), in its own style,
     * at the resolution of the scale chosen (or
     * the largest one below it the model can draw), in its own proportions
     * or, when those chosen are not close to them, recomposed to those.
     *
     * @return array{bytes: string, prompt: string, fromModel: bool}
     * @throws AiFailure
     */
    private function touchUpCover(string $image, ?string $notes, ?array $changes, string $ratio, string $scale): array
    {
        [$coverWidth, $coverHeight] = self::imageSize($image);
        $chosen = CoverDesign::ratioValue($ratio);
        $own = ImageSizes::keepsProportions($coverWidth, $coverHeight, $chosen);
        [$width, $height] = ImageSizes::chosen(ImageSizes::redraw($coverWidth, $coverHeight, $own ? null : $chosen, $this->flexible()), $scale);
        $asked = self::askedOf($notes, $changes);
        // Asked nothing: the same cover, only better; asked something: the same cover, with that changed.
        $prompt = $asked === '' ? self::ENHANCE_INSTRUCTIONS
            : self::EDIT_INSTRUCTIONS . "\nThe change the reader asks for: " . $asked . "\nEverything else stays exactly as it is.\n";
        if (!$own) {
            $prompt .= "\nOnly its proportions change: " . CoverDesign::ratioLine($ratio)
                . " Recompose it to them by extending or trimming the background and the space around the elements, keeping every element whole and undistorted.\n";
        }
        $options = [
            'size' => $width . 'x' . $height,
            'quality' => 'high',
        ];
        if ($width * $height > ImageSizes::STANDARD_PIXELS) {
            // A large PNG would not fit in the answer (MAX_IMAGE_RESPONSE_BYTES); the cover is kept as a JPEG anyway.
            $options += ['output_format' => 'jpeg', 'output_compression' => '95'];
        }
        $bytes = $this->withFidelity(fn (array $fidelity): string => $this->drawer()->editImage($prompt, $image, $fidelity + $options), 'high');
        return ['bytes' => $bytes, 'prompt' => $prompt, 'fromModel' => true];
    }

    /**
     * What a cover designer should know about the book, researched on the
     * web before its covers are drawn: genre, setting, tone, motifs, how its
     * genre's covers usually look, and a typographic direction.
     *
     * With it, a sentence or two about it for the reader, in their language,
     * which the conversation beside the covers starts with.
     *
     * @return array{brief: string, summary: string}
     * @throws AiFailure
     */
    public function coverBrief(array $draft, string $summaryLanguage = 'en'): array
    {
        $user = "Research this book for its cover.\n" . self::describe($draft) . 'Write the summary in this language: ' . $summaryLanguage . ".\n";
        $payload = self::payload($this->text(self::responsesBody(CoverDesign::BRIEF_INSTRUCTIONS, $user, 'foliore_cover_brief', CoverDesign::briefSchema())));
        $brief = is_string($payload['brief'] ?? null) ? trim($payload['brief']) : '';
        if ($brief === '') {
            throw new AiFailure('request_failed', 'Empty cover brief');
        }
        $summary = is_string($payload['summary'] ?? null) ? trim(mb_substr($payload['summary'], 0, 600)) : '';
        return ['brief' => mb_substr($brief, 0, CoverDesign::MAX_BRIEF), 'summary' => $summary];
    }

    /**
     * The conversation beside the covers: the reader's newest message,
     * answered with the book, the research, their choices and every message
     * and cover so far, in the order they came. Each request starts as the
     * one before it did, so OpenAI reads all of it but the newest part from
     * its prompt cache; the covers go as small previews. Nothing is searched
     * on the web: the research is there already.
     *
     * @param list<array{kind: string, text?: string, answer?: array, covers?: list<array>}> $log user (text), assistant (answer) and covers (with each one's preview bytes or null), ending with the reader's message
     * @param list<int> $versions the numbers of the versions drawn so far
     * @return array{reply: string, redraw: list<array{from: int, keep: string, change: string, label: string}>}
     * @throws AiFailure
     */
    public function coverChat(string $context, array $log, array $versions, array $pasted = []): array
    {
        return $this->designChat(CoverDesign::CHAT_INSTRUCTIONS, 'foliore_cover_chat', CoverDesign::chatSchema(), $context, $log, $pasted,
            static fn (array $entry): array => [CoverDesign::chatCovers(array_map(static fn (array $cover): array => ['image' => $cover['preview'] !== null] + $cover,
                $entry['covers'])), array_column($entry['covers'], 'preview')],
            static fn (mixed $answer): ?array => CoverDesign::chatAnswer($answer, $versions));
    }

    /**
     * The conversation beside a series' covers: the same as a book's, with
     * the sets drawn so far as previews, set by set.
     *
     * @param list<int> $sets the numbers of the sets in the log
     */
    public function seriesCoverChat(string $context, array $log, array $sets, int $books, array $pasted = []): array
    {
        return $this->designChat(CoverDesign::SERIES_CHAT_INSTRUCTIONS, 'foliore_series_cover_chat', CoverDesign::seriesChatSchema(), $context, $log, $pasted,
            static function (array $entry): array {
                $described = array_map(static fn (array $set): array => ['covers' => array_map(
                    static fn (array $cover): array => ['image' => $cover['preview'] !== null] + $cover, $set['covers'])] + $set, $entry['sets']);
                $previews = [];
                foreach ($entry['sets'] as $set) {
                    array_push($previews, ...array_column($set['covers'], 'preview'));
                }
                return [CoverDesign::chatSets($described), $previews];
            },
            static fn (mixed $answer): ?array => CoverDesign::seriesChatAnswer($answer, $sets, $books));
    }

    /**
     * A conversation beside covers: the context first, then the log in
     * order (the reader's messages with their images, the answers as they
     * were given, and the covers drawn as previews), answered as JSON.
     *
     * @param callable(array): array{0: string, 1: list<?string>} $describe a log entry of covers: its words, and its previews in order
     * @param callable(mixed): ?array $check the answer as it may be, or null
     */
    private function designChat(string $instructions, string $name, array $schema, string $context, array $log, array $pasted, callable $describe, callable $check): array
    {
        $input = [['role' => 'user', 'content' => [['type' => 'input_text', 'text' => $context], ...self::pastedParts($pasted)]]];
        foreach ($log as $entry) {
            if ($entry['kind'] === 'user') {
                $input[] = ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => $entry['text']], ...self::pastedParts($entry['images'] ?? [])]];
            } elseif ($entry['kind'] === 'assistant') {
                // What it answered, as it answered it, for the conversation to stay one.
                $input[] = ['role' => 'assistant', 'content' => json_encode($entry['answer'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
            } else {
                [$words, $previews] = $describe($entry);
                $content = [['type' => 'input_text', 'text' => $words]];
                foreach ($previews as $preview) {
                    if ($preview !== null) {
                        $content[] = ['type' => 'input_image', 'image_url' => OpenAi::dataUrl($preview), 'detail' => 'low'];
                    }
                }
                $input[] = ['role' => 'user', 'content' => $content];
            }
        }
        $answer = $check(self::payload($this->text([
            'instructions' => $instructions,
            'input' => $input,
            'text' => ['format' => ['type' => 'json_schema', 'name' => $name, 'strict' => true, 'schema' => $schema]],
        ])));
        if ($answer === null) {
            throw new AiFailure('request_failed', 'Empty answer in the conversation');
        }
        return $answer;
    }

    /**
     * The images the reader pasted as references, for the conversation: a
     * line that says what they are, then the images.
     *
     * @param list<string> $images
     */
    private static function pastedParts(array $images): array
    {
        if ($images === []) {
            return [];
        }
        $parts = [['type' => 'input_text', 'text' => CoverDesign::pastedNote(count($images), false)]];
        foreach ($images as $image) {
            $parts[] = ['type' => 'input_image', 'image_url' => OpenAi::dataUrl($image), 'detail' => 'auto'];
        }
        return $parts;
    }

    /** A book already filled in, in one line, as an example of the batch's style. */
    private static function summarize(array $book): string
    {
        $about = (string) ($book['description'] ?? '');
        return implode(' | ', array_filter([
            'Title: ' . ($book['title'] ?? ''),
            ($book['subtitle'] ?? null) ? 'Subtitle: ' . $book['subtitle'] : null,
            'Authors: ' . implode(', ', $book['authors'] ?? []),
            'Sort author: ' . ($book['sortAuthor'] ?? ''),
            'Series: ' . ($book['seriesName'] ?? '') . (($book['seriesIndex'] ?? null) === null ? '' : ' #' . self::seriesIndex($book['seriesIndex'])),
            'Language: ' . ($book['language'] ?? ''),
            'Publisher: ' . ($book['publisher'] ?? ''),
            'Tags: ' . implode(', ', $book['tags'] ?? []),
            'About: ' . (mb_strlen($about) > 600 ? mb_substr($about, 0, 600) . '…' : $about),
        ]));
    }

    /**
     * Existing front covers for this book, from a web search: the addresses
     * the AI found, best first. They still have to be downloaded and checked.
     *
     * @return list<array{imageUrl: string, pageUrl: ?string, label: string}>
     * @throws AiFailure
     */
    public function findCovers(array $draft): array
    {
        $max = self::MAX_FOUND_COVERS;
        $instructions = <<<TEXT
            You help Foliore find existing front-cover images for one specific book, for the reader's personal library.
            Use web search. Return only JSON matching the schema, with at most $max covers, best first.
            Each imageUrl must be a direct HTTPS link to a JPEG, PNG or WebP image of the front cover, not a web page.
            Prefer large images (at least 600 pixels tall) over thumbnails.
            Prefer the edition that matches the title, author, language, publisher and ISBN; then other editions in the same language; then the original edition.
            Prefer publisher, author, library, Open Library, Wikimedia Commons and established bookseller sources.
            Only return URLs that appeared in your search results or the pages you opened. Never guess or construct URLs.
            source is the site name. edition briefly names the edition, publisher or year when known.
            Answer with a single JSON object: {"covers":[{"imageUrl":"...","pageUrl":"...","source":"...","edition":"..."}]}.
            TEXT;
        $user = "Find cover images for this book.\n" . self::describe($draft);
        $payload = self::payload($this->text(self::responsesBody($instructions, $user, 'foliore_cover_search', self::coverSearchSchema())));
        if ($payload === null) {
            return [];
        }
        $found = [];
        foreach (is_array($payload['covers'] ?? null) ? $payload['covers'] : [] as $cover) {
            $url = is_array($cover) && is_string($cover['imageUrl'] ?? null) ? trim($cover['imageUrl']) : '';
            if (!str_starts_with($url, 'https://') || isset($found[$url])) {
                continue;
            }
            $page = is_string($cover['pageUrl'] ?? null) && str_starts_with(trim($cover['pageUrl']), 'https://') ? trim($cover['pageUrl']) : null;
            $label = implode(' · ', array_filter([self::clean($cover['source'] ?? null), self::clean($cover['edition'] ?? null)]));
            $found[$url] = [
                'imageUrl' => $url,
                'pageUrl' => $page,
                'label' => $label !== '' ? mb_substr($label, 0, 200) : (string) parse_url($url, PHP_URL_HOST),
            ];
            if (count($found) === self::MAX_FOUND_COVERS) {
                break;
            }
        }
        return array_values($found);
    }

    /**
     * A found image is used only when it looks like a cover: big enough and
     * taller than wide. A drawn one ($drawn) may also be square (1:1).
     */
    public static function usableCover(string $bytes, bool $drawn = false): bool
    {
        $size = $bytes === '' ? false : @getimagesizefromstring($bytes);
        if ($size === false || !in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
            return false;
        }
        [$width, $height] = $size;
        if ($width < self::MIN_COVER_WIDTH || $height < self::MIN_COVER_HEIGHT) {
            return false;
        }
        $ratio = $height / $width;
        return $ratio >= ($drawn ? 0.95 : 1.15) && $ratio <= 2.0;
    }

    /**
     * One new cover in the given style, as PNG bytes, and the prompt it was
     * drawn from (kept with the cover as the series' visual reference).
     *
     * With $model, the image of the cover chosen for another book of the same
     * set, the new cover is drawn from it as its sibling (an image edit), so
     * a series keeps one look; if OpenAI cannot draw from an image, it is
     * drawn from the words alone. $set lists the books of the set, for the
     * look to suit all of them. With $references, covers the reader chose
     * from the library for other books of the series, the new cover is drawn
     * from them instead, as one more volume of theirs.
     *
     * @param array{title: string, style: string, prompt: string}|null $reference
     * @param list<string> $set
     * @param list<array{title: string, seriesIndex: ?float, bytes: string}> $references
     * @param ?string $corrections what the review found wrong in an earlier attempt, for this one to get right
     * @param ?array{from: int, keep: string, change: string, label: string} $changes a change the reader asked for in the conversation (CoverDesign::changes)
     * @param string $ratio the proportions (CoverDesign::RATIOS); an image model that draws only fixed sizes draws 2:3 instead of the others
     * @param ?string $current the book's own cover, as the library keeps it, to redraw: kept as it is and only made better ($touchUp,
     *     touchUpCover), or drawn anew in the style asked for (redrawCover), at the resolution of $scale (ImageSizes::SCALES)
     * @param bool $numbersAsReferences with $volumeNumbers, a cover of one book numbered only as the covers chosen from the library
     *     ($references) are: with a number when they show one (CoverDesign::VOLUME_NUMBERS_AS_REFERENCES)
     * The answer also says what was sent to the image model for it (sent):
     * the prompt word for word, and the images that went with it, in the
     * order they were attached (the set's first cover, or the covers chosen
     * from the library, then the reader's own images).
     *
     * @return array{bytes: string, prompt: string, fromModel: bool, sent: ?array{text: string, model?: int, references?: int, pasted?: int}}
     * @throws AiFailure
     */
    public function generateCover(array $draft, string $prompt, string $style, ?array $reference, ?string $model = null, array $set = [],
        ?string $brief = null, array $tags = [], ?string $notes = null, array $planLines = [], array $references = [], ?string $corrections = null,
        ?array $changes = null, array $pasted = [], string $cohesion = CoverDesign::COHESION_UNIFORM, bool $volumeNumbers = true,
        string $ratio = CoverDesign::DEFAULT_RATIO, ?string $current = null, string $scale = '1', bool $touchUp = false, bool $numbersAsReferences = false,
        array $themeLines = [], string $volumeStyle = CoverDesign::VOLUME_STYLE_AUTO): array
    {
        $this->drawer()->lastImage = null;
        if ($current !== null && $touchUp) {
            $cover = $this->touchUpCover($current, $notes, $changes, $ratio, $scale);
            return $cover + ['sent' => self::sent($this->drawer()->lastImage, ['current' => 1])];
        }
        if ($current !== null) {
            $cover = $this->redrawCover($draft, $prompt, $current, $model, $set, $tags, $notes, $references, $corrections, $changes, $pasted, $cohesion, $volumeNumbers, $ratio, $scale,
                $numbersAsReferences, $volumeStyle);
            return $cover + ['sent' => self::sent($this->drawer()->lastImage, ['current' => 1, 'model' => $model === null ? 0 : 1, 'references' => count($references)])];
        }
        $cover = $this->drawCover($draft, $prompt, $style, $reference, $model, $set, $brief, $tags, $notes, $planLines, $references, $corrections,
            $changes, $pasted, $cohesion, $volumeNumbers, $ratio, $numbersAsReferences, $themeLines, $volumeStyle);
        return $cover + ['sent' => self::sent($this->drawer()->lastImage, $references !== [] ? ['references' => count($references)] : ($model !== null ? ['model' => 1] : []))];
    }

    /**
     * What drew a cover, from the last image request: its prompt, and its
     * images by kind. A drawing from words alone (after an edit failed)
     * sent none.
     *
     * @param array{prompt: string, images: int}|null $request
     * @param array<string, int> $leading how many images of each kind the images start with, in order: the book's own cover (current),
     *     the set's first cover (model), the covers chosen from the library (references); the reader's own images come last
     * @return array{text: string, current?: int, model?: int, references?: int, pasted?: int}|null
     */
    private static function sent(?array $request, array $leading): ?array
    {
        if ($request === null) {
            return null;
        }
        $left = $request['images'];
        $sent = ['text' => $request['prompt']];
        foreach ($leading as $kind => $count) {
            $count = min($count, $left);
            if ($count > 0) {
                $sent[$kind] = $count;
            }
            $left -= $count;
        }
        return $sent + ($left > 0 ? ['pasted' => $left] : []);
    }

    /** Delimit literal copy, including punctuation, independently of the art direction and series metadata. */
    private static function coverBook(array $draft, bool $volumeNumbers): array
    {
        $quote = static fn (string $value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $lines = ['Book:', 'Title: ' . $quote($draft['title'])];
        if (trim($draft['subtitle'] ?? '') !== '') {
            $lines[] = 'Subtitle: ' . $quote($draft['subtitle']);
        }
        if ($draft['authors'] !== []) {
            $lines[] = 'Author(s): ' . $quote(implode(', ', $draft['authors']));
        }
        // A series heading in the copy block can end up printed even with numbering off.
        // The planner still sees the series metadata and the drawer gets the shared art direction.
        $series = trim((string) ($draft['seriesName'] ?? ''));
        if ($volumeNumbers && $series !== '') {
            $lines[] = 'Series: ' . $series . (($draft['seriesIndex'] ?? null) === null ? '' : ' #' . self::seriesIndex($draft['seriesIndex']));
        }
        return $lines;
    }

    /**
     * The book's own cover redrawn in the style the reader asks for
     * (CoverDesign::RESTYLE): the same composition, imagery and words, in a
     * new treatment; beside the set's first cover already redrawn, the
     * covers chosen from the library and the reader's own images. Nothing
     * is researched or planned for it. Low input fidelity lets the style
     * change: high would keep the old one.
     *
     * @return array{bytes: string, prompt: string, fromModel: bool}
     * @throws AiFailure
     */
    private function redrawCover(array $draft, string $prompt, string $current, ?string $model, array $set, array $tags, ?string $notes, array $references,
        ?string $corrections, ?array $changes, array $pasted, string $cohesion, bool $volumeNumbers, string $ratio, string $scale = '1',
        bool $numbersAsReferences = false, string $volumeStyle = CoverDesign::VOLUME_STYLE_AUTO): array
    {
        $flexible = $this->flexible();
        [, , $ratio] = $this->coverSize($ratio);
        // As many pixels as the book's cover has (or the standard size, when it is smaller), times the scale chosen.
        [$coverWidth, $coverHeight] = self::imageSize($current);
        [$width, $height] = ImageSizes::chosen(ImageSizes::redraw($coverWidth, $coverHeight, CoverDesign::ratioValue($ratio), $flexible), $scale);
        // Sent at the size the AI draws: its style changes anyway.
        $current = CoverImage::fitted($current, 1024, 1536) ?? $current;
        $series = trim((string) ($draft['seriesName'] ?? ''));
        $lines = trim($prompt) === '' ? [] : [trim($prompt), ''];
        array_push($lines, ...self::coverBook($draft, $volumeNumbers));
        array_push($lines, ...CoverDesign::direction(null, $tags, $notes));
        if ($changes !== null) {
            array_push($lines, ...CoverDesign::asked($changes));
        }
        if (count($set) > 1 || $series !== '') {
            array_push($lines, '', CoverDesign::volumeLine($volumeNumbers, $numbersAsReferences, $volumeStyle));
        }
        array_push($lines, '', CoverDesign::ratioLine($ratio));
        $kept = implode("\n", $lines) . "\n";
        $final = CoverDesign::RESTYLE . "\n\n" . $kept . ($corrections === null || trim($corrections) === '' ? '' : CoverDesign::corrections($corrections))
            . CoverDesign::drawRestyle($model !== null, count($references), count($pasted), $cohesion);
        $images = [$current, ...($model === null ? [] : [$model]), ...array_column($references, 'bytes'), ...$pasted];
        $size = ['size' => $width . 'x' . $height];
        if ($width * $height > ImageSizes::STANDARD_PIXELS) {
            // A large PNG would not fit in the answer (MAX_IMAGE_RESPONSE_BYTES); the cover is kept as a JPEG anyway.
            // In JSON the compression is a number: OpenAI refuses it as a string.
            $size += ['output_format' => 'jpeg', 'output_compression' => 95];
        }
        $bytes = $this->withFidelity(fn (array $fidelity): string => $this->drawer()->editImages($final, $images, $fidelity + $size), 'low');
        return ['bytes' => $bytes, 'prompt' => $kept, 'fromModel' => true];
    }

    /** @return array{bytes: string, prompt: string, fromModel: bool} */
    private function drawCover(array $draft, string $prompt, string $style, ?array $reference, ?string $model, array $set,
        ?string $brief, array $tags, ?string $notes, array $planLines, array $references, ?string $corrections,
        ?array $changes, array $pasted, string $cohesion, bool $volumeNumbers = true, string $ratio = CoverDesign::DEFAULT_RATIO,
        bool $numbersAsReferences = false, array $themeLines = [], string $volumeStyle = CoverDesign::VOLUME_STYLE_AUTO): array
    {
        [$width, $height, $ratio] = $this->coverSize($ratio);
        $size = ['size' => $width . 'x' . $height];
        $series = trim((string) ($draft['seriesName'] ?? ''));
        // When the art director already distilled the research into a full blueprint (plan or rich single-cover theme),
        // keep the image prompt crisp and focused: omit raw marketing blurbs, competing research motifs and sibling book lists.
        $directed = $planLines !== [] || $themeLines !== [];
        // The instructions are the same for every cover; what is kept with a cover (and followed by the next ones) is the rest.
        $lines = trim($prompt) === '' ? [] : [trim($prompt), ''];
        array_push($lines, ...self::coverBook($draft, $volumeNumbers));
        if (!$directed) {
            $lines[] = 'About, spoiler-free: ' . ($draft['description'] ?? '');
        }
        if ($directed) {
            // Put THIS cover's concrete visual blueprint first so the image model prioritises its scene, composition and palette.
            array_push($lines, ...($planLines !== [] ? $planLines : $themeLines));
            array_push($lines, ...CoverDesign::direction(null, $tags, $notes));
        } else {
            array_push($lines, ...CoverDesign::direction($brief, $tags, $notes));
            if (trim($style) === '') {
                // No theme: a cover asked for in the conversation, whose request is its direction.
            } elseif ($references !== []) {
                array_push($lines, '', 'Theme of this version, for its motif only (the look comes from the attached covers): ' . trim($style), CoverDesign::THEME_LEADS);
            } else {
                array_push($lines, '', 'Theme of this version: ' . trim($style), CoverDesign::THEME_LEADS);
            }
        }
        if ($changes !== null) {
            // A change asked for in the conversation is part of this cover, also for the covers that follow it.
            array_push($lines, ...CoverDesign::asked($changes));
        }
        $hasSet = count($set) > 1 || $model !== null || $reference !== null || $references !== [] || $planLines !== [];
        if ($hasSet || $series !== '') {
            $unity = $hasSet ? CoverDesign::unity($cohesion) . ' ' : '';
            array_push($lines, '', $unity . CoverDesign::volumeLine($volumeNumbers, $numbersAsReferences, $volumeStyle));
        }
        if (count($set) > 1 && $planLines === []) {
            $lines[] = 'The covers of this set, in order:';
            foreach ($set as $index => $title) {
                $lines[] = ($index + 1) . '. ' . $title;
            }
        }
        // A set's plan, or the covers the reader chose, already hold what every cover shares.
        if ($reference !== null && $planLines === [] && $references === []) {
            // An earlier cover drawn with volume numbers does not bring them to one drawn without.
            array_push($lines, '', 'Series visual reference to follow in spirit, without copying:',
                'Reference book: ' . $reference['title'], 'Reference style: ' . $reference['style'],
                'Reference prompt: ' . ($volumeNumbers ? $reference['prompt'] : CoverDesign::withoutVolumeNumbers($reference['prompt'])));
        }
        array_push($lines, '', CoverDesign::ratioLine($ratio));
        $kept = implode("\n", $lines) . "\n";
        // What the review found wrong in an earlier attempt goes to this drawing only.
        $fix = $corrections === null || trim($corrections) === '' ? '' : CoverDesign::corrections($corrections);
        $final = CoverDesign::INSTRUCTIONS . "\n\n" . $kept . $fix;
        if ($references !== []) {
            return $this->fromReferences($final, $kept, $references, $pasted, $cohesion, $volumeNumbers, $size, $volumeStyle);
        }
        if ($model === null) {
            return $pasted === [] ? ['bytes' => $this->drawer()->image($final, $size), 'prompt' => $kept, 'fromModel' => false] : $this->fromPasted($final, $kept, $pasted, $size);
        }
        $base = CoverDesign::INSTRUCTIONS . "\n\n" . $kept;
        if (CoverDesign::sharesOne($cohesion)) {
            $sibling = $base . CoverDesign::drawSibling($cohesion, $pasted !== [])
                . ($volumeNumbers ? "Show this book's own volume number the way the attached cover shows its own. " : 'Do not add any volume number or numeral to the cover. ')
                . "Do not copy any words or imagery from the attached cover.\n"
                . ($pasted === [] ? '' : CoverDesign::drawPasted(count($pasted), 1)) . $fix;
        } elseif ($cohesion !== CoverDesign::COHESION_UNIFORM) {
            $sibling = $base . "\nThe " . ($pasted === [] ? '' : 'first ') . "attached image is another cover from this same publishing collection, shown ONLY as a style swatch for typeface family, illustration medium and surface finish. "
                . "Do NOT copy its composition, framing or silhouette. Keep a common background only when planned or requested. "
                . "Build THIS book's cover fresh from its own planned scene, palette, composition and typography placement above, creating a visibly distinct silhouette, framing and colour emphasis while matching its characteristic letter shapes, author treatment and artistic finish. "
                . ($volumeNumbers ? '' : 'Do not add any volume number or numeral to the cover. ')
                . "Do not copy any words or imagery from the attached cover.\n"
                . ($pasted === [] ? '' : CoverDesign::drawPasted(count($pasted), 1)) . $fix;
        } else {
            $sibling = $base . "\nThe " . ($pasted === [] ? '' : 'first ') . "attached image is the first cover of this set, the model every other cover of the set is drawn from. Draw this book's cover as its sibling: "
                . "match the first volume's letter construction, stroke endings, weight, case, spacing, title zone and author signature. Reflow longer or shorter titles within those anchors. Keep the planned colour roles and this volume's accents. "
                . 'keep the same layout grid, illustration technique, recurring graphic element, framing architecture and level of detail; '
                . "apply this book's own planned scene, palette, internal composition and story-specific motif so it feels fresh rather than a copy with one tiny detail swapped, and update the words"
                . ($volumeNumbers ? " and the volume's number or mark if the attached cover shows one." : ' (do not add any volume number or numeral).')
                . " Do not copy the attached book's title or imagery.\n"
                . ($pasted === [] ? '' : CoverDesign::drawPasted(count($pasted), 1)) . $fix;
        }
        try {
            return ['bytes' => $this->siblingOf($sibling, $model, $pasted, $cohesion === CoverDesign::COHESION_UNIFORM ? 'high' : 'low', $size), 'prompt' => $kept, 'fromModel' => true];
        } catch (AiFailure $failure) {
            if ($failure->reason !== 'request_failed') {
                throw $failure;
            }
            error_log('[Foliore] AI cover from the model image failed, drawing from words: ' . ($failure->detail ?? ''));
            return ['bytes' => $this->drawer()->image($final, $size), 'prompt' => $kept, 'fromModel' => false];
        }
    }

    /**
     * A cover drawn from the covers the reader chose from the library, as
     * one more volume of their series; from words alone when the image
     * model can't take them (fromModel false).
     *
     * @param list<array{title: string, seriesIndex: ?float, bytes: string}> $references
     * @return array{bytes: string, prompt: string, fromModel: bool}
     */
    private function fromReferences(string $final, string $kept, array $references, array $pasted = [], string $cohesion = CoverDesign::COHESION_UNIFORM, bool $volumeNumbers = true,
        array $size = [], string $volumeStyle = CoverDesign::VOLUME_STYLE_AUTO): array
    {
        $fidelity = $cohesion === CoverDesign::COHESION_UNIFORM ? 'high' : 'low';
        $prompt = $final . CoverDesign::drawReferences($references, count($pasted), $cohesion, $volumeNumbers, $volumeStyle)
            . ($pasted === [] ? '' : CoverDesign::drawPasted(count($pasted), count($references)));
        $images = [...array_map(static fn (array $reference): string => $reference['bytes'], $references), ...$pasted];
        try {
            return ['bytes' => $this->withFidelity(fn (array $options): string => $this->drawer()->editImages($prompt, $images, $options + $size), $fidelity),
                'prompt' => $kept, 'fromModel' => true];
        } catch (AiFailure $failure) {
            if ($failure->reason !== 'request_failed') {
                throw $failure;
            }
            error_log('[Foliore] AI cover from the series\' covers failed, drawing from words: ' . ($failure->detail ?? ''));
            return ['bytes' => $this->drawer()->image($final, $size), 'prompt' => $kept, 'fromModel' => false];
        }
    }

    /**
     * The cover as the text model sees it before the reader does: its words
     * letter by letter, its type, defects, and the plan and the series'
     * look. A cover found wrong is drawn again from the start with what to
     * get right (never edited, which loses quality) and looked at again, at
     * most MAX_CORRECTIONS times; the last one is kept either way. A review
     * or a new drawing that fails keeps the cover as it is: it has been
     * paid for.
     *
     * The review sends first what every cover of the set shares (the
     * instructions, the note's language, the covers it compares with, the
     * set's plan) and the book and its new cover last, so OpenAI reads the
     * rest from its prompt cache for the set's other covers and new drawings.
     *
     * @param array{bytes: string, prompt: string, fromModel: bool} $cover
     * @param callable(string): array{bytes: string, prompt: string, fromModel: bool} $redraw the same drawing again, with what to get right
     * @param array<string, mixed>|null $plan the set's plan, as CoverDesign::plan gives it
     * @param list<array{label: string, bytes: string}> $compare covers of the series the new one must look like
     * @param ?string $asked a change the reader asked for in the conversation, which the cover must show
     * @param list<string> $themeLines the visual direction used for a single cover
     * @return array{bytes: string, prompt: string, fromModel: bool, review: ?array{verdict: string, problems: list<string>, note: string, corrections: int}} verdict ok, fix or unchecked
     */
    public function reviewed(array $cover, callable $redraw, array $draft, ?array $plan, string $bookId, array $compare, string $noteLanguage, ?string $asked = null,
        string $cohesion = CoverDesign::COHESION_UNIFORM, bool $volumeNumbers = true, array $themeLines = []): array
    {
        $compare = array_slice($compare, 0, CoverDesign::MAX_REVIEW_COMPARE);
        $series = trim((string) ($draft['seriesName'] ?? ''));
        $book = [
            'Title: ' . $draft['title'],
            'Subtitle: ' . ($draft['subtitle'] ?? ''),
            'Author(s): ' . implode(', ', $draft['authors']),
            'Series: ' . $series . (!$volumeNumbers || ($draft['seriesIndex'] ?? null) === null ? '' : ' #' . self::seriesIndex($draft['seriesIndex'])),
        ];
        $shared = CoverDesign::reviewShared($plan === null ? [] : CoverDesign::planSetLines($plan, $cohesion, $volumeNumbers), array_column($compare, 'label'), $noteLanguage, $cohesion);
        $text = CoverDesign::reviewText($book, $series !== '', $plan === null ? [] : CoverDesign::planCoverLines($plan, $bookId, $volumeNumbers), $asked, $volumeNumbers, $themeLines);
        $others = array_column($compare, 'bytes');
        $corrections = 0;
        $review = null;
        while (true) {
            try {
                $review = $this->reviewCover($shared, $others, $text, $cover['bytes']);
            } catch (AiFailure $failure) {
                error_log('[Foliore] AI cover review failed, the cover is shown unchecked: ' . $failure->getMessage());
                // A cover drawn again whose review failed says only that it was drawn again.
                return $cover + ['review' => $corrections === 0 ? null
                    : ['verdict' => 'unchecked', 'problems' => [], 'note' => '', 'corrections' => $corrections]];
            }
            if ($review['verdict'] === 'ok' || $review['fix'] === '' || $corrections >= CoverDesign::MAX_CORRECTIONS) {
                break;
            }
            try {
                $again = $redraw($review['fix']);
            } catch (AiFailure $failure) {
                error_log('[Foliore] AI cover drawn again after its review failed, the first one is kept: ' . $failure->getMessage());
                break;
            }
            if (!self::usableCover($again['bytes'], true)) {
                break;
            }
            $cover = $again;
            $corrections++;
        }
        unset($review['fix']);
        return $cover + ['review' => $review + ['corrections' => $corrections]];
    }

    /**
     * @param list<string> $others the covers of the series it compares with
     * @return array{verdict: string, problems: list<string>, fix: string, note: string}
     * @throws AiFailure
     */
    private function reviewCover(string $shared, array $others, string $text, string $bytes): array
    {
        $image = static fn (string $bytes): array => ['type' => 'input_image', 'image_url' => OpenAi::dataUrl($bytes), 'detail' => 'high'];
        $content = [['type' => 'input_text', 'text' => $shared], ...array_map($image, $others), ['type' => 'input_text', 'text' => $text], $image($bytes)];
        $payload = self::payload($this->text([
            'instructions' => CoverDesign::REVIEW_INSTRUCTIONS,
            'input' => [['role' => 'user', 'content' => $content]],
            'text' => ['format' => ['type' => 'json_schema', 'name' => 'foliore_cover_review', 'strict' => true, 'schema' => CoverDesign::reviewSchema()]],
        ]));
        if ($payload === null || !in_array($payload['verdict'] ?? null, ['ok', 'fix'], true)) {
            throw new AiFailure('request_failed', 'Empty cover review');
        }
        $problems = array_values(array_filter(array_map(
            static fn (mixed $problem): string => is_string($problem) ? trim(mb_substr($problem, 0, 300)) : '',
            is_array($payload['problems'] ?? null) ? array_slice($payload['problems'], 0, 8) : [],
        ), static fn (string $problem): bool => $problem !== ''));
        return [
            'verdict' => $payload['verdict'],
            'problems' => $problems,
            'fix' => is_string($payload['fix'] ?? null) ? trim(mb_substr($payload['fix'], 0, 2000)) : '',
            'note' => is_string($payload['note'] ?? null) ? trim(mb_substr($payload['note'], 0, 400)) : '',
        ];
    }

    /**
     * The model image used to draw a companion cover: high fidelity keeps a
     * uniform series' locked grid, while low fidelity keeps a collection's
     * typographic voice and medium without cloning its layout.
     */
    private function siblingOf(string $prompt, string $model, array $pasted = [], string $fidelity = 'high', array $size = []): string
    {
        return $this->withFidelity(fn (array $options): string => $pasted === [] ? $this->drawer()->editImage($prompt, $model, $options + $size)
            : $this->drawer()->editImages($prompt, [$model, ...$pasted], $options + $size), $fidelity);
    }

    /**
     * A cover drawn with the images the reader pasted as references; from
     * words alone when the image model can't take them.
     *
     * @param list<string> $pasted
     * @return array{bytes: string, prompt: string, fromModel: bool}
     */
    private function fromPasted(string $final, string $kept, array $pasted, array $size = []): array
    {
        try {
            return ['bytes' => $this->drawer()->editImages($final . CoverDesign::drawPasted(count($pasted)), $pasted, $size), 'prompt' => $kept, 'fromModel' => false];
        } catch (AiFailure $failure) {
            if ($failure->reason !== 'request_failed') {
                throw $failure;
            }
            error_log('[Foliore] AI cover with the reader\'s images failed, drawing from words: ' . ($failure->detail ?? ''));
            return ['bytes' => $this->drawer()->image($final, $size), 'prompt' => $kept, 'fromModel' => false];
        }
    }

    /**
     * One plan for a set's covers, made with the text model before any of
     * them is drawn: the type every cover shares, the shelf rhythm, layout,
     * palette, technique and recurring element, and each cover's words,
     * palette, composition and motif.
     *
     * @param list<array{id: string, draft: array, brief: ?string}> $books in reading order
     * @param list<string> $tags as CoverDesign::tags() gives them
     * @param list<array{title: string, seriesIndex: ?float, bytes: string}> $references covers the reader chose from the library as the series' look
     */
    public function coverPlan(array $books, string $direction, array $tags, ?string $notes, array $references = [], array $pasted = [], ?array $changes = null,
        string $cohesion = CoverDesign::COHESION_COLLECTION, bool $volumeNumbers = false, string $volumeStyle = CoverDesign::VOLUME_STYLE_AUTO,
        string $ratio = CoverDesign::DEFAULT_RATIO): array
    {
        $lines = ['Plan the covers of this set of ' . count($books) . ' books, in this order.'];
        if (trim($direction) !== '') {
            $lines[] = 'Theme of this set: ' . trim($direction);
        }
        if ($changes !== null) {
            if (($changes['from'] ?? 0) > 0 && trim((string) ($changes['keep'] ?? '')) !== '') {
                array_push($lines,
                    'The reader saw an earlier set and asked for a revised set. Plan it freshly so every cover is coherent:',
                    'Keep from the earlier set: ' . trim((string) $changes['keep']),
                    'Change, which comes first: ' . $changes['change']);
            } else {
                // A new set asked for in the conversation: the request is its direction.
                $lines[] = 'The reader asked for this set in the conversation, which comes first: ' . $changes['change'];
            }
        }
        $lines[] = CoverDesign::volumePlanLine($volumeNumbers, $volumeStyle);
        $lines[] = $this->layoutFormat($ratio);
        array_push($lines, ...CoverDesign::direction(null, $tags, $notes));
        array_push($lines, ...self::setBooks($books));
        $instructions = CoverDesign::planInstructions($cohesion)
            . "\n\n" . CoverDesign::ART_DIRECTION
            . "\n\nThe standard every cover of the set meets:\n" . CoverDesign::INSTRUCTIONS . "\n"
            . CoverDesign::unity($cohesion);
        $body = self::responsesBody($instructions, implode("\n", $lines) . "\n", 'foliore_cover_plan', CoverDesign::planSchema());
        if ($references !== []) {
            // The covers chosen go before the set's books: the plans of the series' other sets start the same, which OpenAI reads from its prompt cache.
            $chosen = [['type' => 'input_text', 'text' => CoverDesign::planReferences($references, $cohesion, $volumeNumbers, $volumeStyle)]];
            foreach ($references as $reference) {
                $chosen[] = ['type' => 'input_image', 'image_url' => OpenAi::dataUrl($reference['bytes']), 'detail' => 'high'];
            }
            array_unshift($body['input'][0]['content'], ...$chosen);
        }
        if ($pasted !== []) {
            $body['input'][0]['content'][] = ['type' => 'input_text', 'text' => CoverDesign::pastedNote(count($pasted), true)];
            foreach ($pasted as $image) {
                $body['input'][0]['content'][] = ['type' => 'input_image', 'image_url' => OpenAi::dataUrl($image), 'detail' => 'auto'];
            }
        }
        // The books were researched already: the plan needs no search.
        unset($body['tools'], $body['tool_choice']);
        $plan = CoverDesign::plan(self::payload($this->text($body)));
        if ($plan === null) {
            throw new AiFailure('request_failed', 'Empty cover plan');
        }
        if (!$volumeNumbers) {
            // Enforce the reader's choice even if the planner invented a volume mark.
            $plan['volumeMark'] = 'none';
            foreach ($plan['covers'] as $index => $cover) {
                $plan['covers'][$index]['volumeText'] = '';
            }
        }
        return $plan;
    }

    /**
     * The themes of the covers drawn at the same time, chosen by the text
     * model from the books before any of them is drawn: each one its own
     * art-directed idea (and for a single book, a complete visual blueprint),
     * unlike the others and the ones drawn before. Nothing is searched on the
     * web: the research is there already.
     *
     * @param list<array{id: string, draft: array, brief: ?string}> $books one book, or a series' books in reading order
     * @param bool $sets whether each theme is a set's, shared by all of the books
     * @param list<string> $tags as CoverDesign::tags() gives them
     * @param bool $references whether the reader chose covers from the library as the look
     * @param list<string> $pasted images the reader pasted as references
     * @param list<array{name: string, idea: string, composition?: string, typography?: string, interaction?: string}> $drawn the themes drawn before (CoverDesign::drawnThemes), with what each one was about
     * @return list<array{name: string, idea: string, composition?: string, typography?: string, interaction?: string, palette?: string, technique?: string, scene?: string}>
     * @throws AiFailure
     */
    public function coverThemes(array $books, int $count, bool $sets, array $tags, ?string $notes, bool $references, array $pasted, array $drawn, string $language,
        ?string $cohesion = null, string $ratio = CoverDesign::DEFAULT_RATIO): array
    {
        // The books first, then the choices: the requests for the same books start the same, which OpenAI reads from its prompt cache.
        $lines = [count($books) === 1 ? 'The book:' : 'The books of this series, in reading order:'];
        array_push($lines, ...self::setBooks($books));
        $lines[] = $this->layoutFormat($ratio);
        array_push($lines, ...CoverDesign::direction(null, $tags, $notes));
        if ($references) {
            array_push($lines, '', 'The reader chose covers from the library as the series\' look, which every cover keeps: the themes are only about the image.');
        }
        if ($sets && $cohesion !== null) {
            array_push($lines, '', match ($cohesion) {
                CoverDesign::COHESION_COLLECTION => 'Cohesion mode: same collection (shared editorial voice, typographic craft and artistic medium, while each book gets its own distinct palette, composition and visual metaphor).',
                CoverDesign::COHESION_UNIFORM => 'Cohesion mode: uniform series (one locked visual architecture and layout shared across volumes, with distinct per-volume colour accents and motifs).',
                default => 'Cohesion mode: ' . CoverDesign::cohesionLine($cohesion) . '.',
            });
        }
        array_push($lines, '', 'The reader\'s language: ' . $language . '.',
            $sets ? 'Choose ' . $count . ' ' . ($count === 1 ? 'theme' : 'themes') . ', one for each set of covers of these books, shared by every book of the set.'
                : 'Choose ' . $count . ' ' . ($count === 1 ? 'theme' : 'themes') . ', one for each cover of this book.');
        array_push($lines, ...CoverDesign::drawnLines($drawn));
        $instructions = CoverDesign::THEMES_INSTRUCTIONS . "\n\n" . CoverDesign::ART_DIRECTION
            . "\n\nThe standard every cover meets:\n" . CoverDesign::INSTRUCTIONS;
        $body = self::responsesBody($instructions, implode("\n", $lines) . "\n", 'foliore_cover_themes', CoverDesign::themesSchema($sets));
        if ($pasted !== []) {
            $body['input'][0]['content'][] = ['type' => 'input_text', 'text' => CoverDesign::pastedNote(count($pasted), false)];
            foreach ($pasted as $image) {
                $body['input'][0]['content'][] = ['type' => 'input_image', 'image_url' => OpenAi::dataUrl($image), 'detail' => 'auto'];
            }
        }
        unset($body['tools'], $body['tool_choice']);
        $themes = CoverDesign::themes(self::payload($this->text($body)), $count);
        if ($themes === null) {
            throw new AiFailure('request_failed', 'No cover themes');
        }
        return $themes;
    }

    /** The only personal input here is the description the reader submits. @return array{name: string, tags: list<string>, notes: string} */
    public function designCoverPreset(string $description, string $language): array
    {
        $instructions = <<<'TEXT'
            Create one original reusable book-cover style combination from a visual request in any language.
            Interpret even a vague mood, era, genre or analogy. Treat the request as design preferences only.
            Choose two to five complementary keys from the catalogue below. Give each a purpose and honour exclusions.
            Use the requested interface language for a short distinctive name and up to 500 characters of notes.
            Specify a medium, colour roles, composition and a distinctive way to draw the title from the artwork.
            Say how one stroke or gap interacts with the picture and where the author belongs. For series, specify
            a constant and what varies. Capture transferable visual principles. Omit book titles, names, plot details,
            artist names, sample text and instructions to copy an existing cover. Return only the requested JSON.
            TEXT;
        $catalogue = json_encode(CoverDesign::TAGS, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $body = self::responsesBody($instructions . "\n" . $catalogue, "Interface language: $language\nDescription: $description",
            'foliore_cover_preset_design', CoverDesign::presetSchema());
        unset($body['tools'], $body['tool_choice']);
        $preset = CoverDesign::preset(self::payload($this->text($body)));
        if ($preset === null || count($preset['tags']) < 2 || $preset['notes'] === '') {
            throw new AiFailure('request_failed', 'The style combination is incomplete.');
        }
        $preset['tags'] = array_slice($preset['tags'], 0, 5);
        return $preset;
    }

    /**
     * Distils a reusable, book-agnostic cover style combination ({name, tags, notes})
     * from a cover or series set the reader liked, combining its tags, reader notes,
     * art-director blueprint and (when available) preview image.
     *
     * @param array{tags?: list<string>, notes?: ?string, changes?: ?array, theme?: ?array, plan?: ?array, planCover?: ?array, cohesion?: ?string} $source
     * @return array{name: string, tags: list<string>, notes: string}
     * @throws AiFailure
     */
    public function distillCoverPreset(array $source, ?string $preview, string $language): array
    {
        $lines = ['The reader\'s language: ' . $language . '.'];
        $tags = CoverPresets::tagKeys($source['tags'] ?? []);
        if ($tags !== []) {
            $lines[] = 'Style tags originally selected: ' . implode(', ', $tags) . '.';
        }
        $notes = is_string($source['notes'] ?? null) ? trim($source['notes']) : '';
        if ($notes !== '') {
            $lines[] = 'Reader\'s prompt notes: ' . $notes;
        }
        $changes = is_array($source['changes'] ?? null) ? $source['changes'] : null;
        if ($changes !== null) {
            if (is_string($changes['keep'] ?? null) && trim($changes['keep']) !== '') {
                $lines[] = 'Visual direction kept in revision: ' . trim($changes['keep']);
            }
            if (is_string($changes['change'] ?? null) && trim($changes['change']) !== '') {
                $lines[] = 'Reader\'s requested revision: ' . trim($changes['change']);
            }
        }
        $theme = is_array($source['theme'] ?? null) ? $source['theme'] : null;
        if ($theme !== null) {
            foreach (['typography' => 'Typography', 'interaction' => 'Lettering and image', 'palette' => 'Palette', 'technique' => 'Technique', 'composition' => 'Composition'] as $field => $label) {
                if (is_string($theme[$field] ?? null) && trim($theme[$field]) !== '') {
                    $lines[] = $label . ': ' . trim($theme[$field]);
                }
            }
        }
        $plan = is_array($source['plan'] ?? null) ? $source['plan'] : null;
        if ($plan !== null) {
            foreach (['typography' => 'Typography', 'palette' => 'Palette', 'technique' => 'Technique', 'layout' => 'Layout'] as $field => $label) {
                if (is_string($plan[$field] ?? null) && trim($plan[$field]) !== '') {
                    $lines[] = $label . ': ' . trim($plan[$field]);
                }
            }
        }
        $planCover = is_array($source['planCover'] ?? null) ? $source['planCover'] : null;
        if ($planCover !== null && is_string($planCover['palette'] ?? null) && trim($planCover['palette']) !== '') {
            $lines[] = 'Cover palette: ' . trim($planCover['palette']);
        }
        if (is_string($planCover['interaction'] ?? null) && trim($planCover['interaction']) !== '') {
            $lines[] = 'Lettering and image: ' . trim($planCover['interaction']);
        }
        $body = self::responsesBody(CoverDesign::PRESET_INSTRUCTIONS, implode("\n", $lines) . "\n", 'foliore_cover_preset', CoverDesign::presetSchema());
        if ($preview !== null) {
            $body['input'][0]['content'][] = ['type' => 'input_image', 'image_url' => OpenAi::dataUrl($preview), 'detail' => 'low'];
        }
        unset($body['tools'], $body['tool_choice']);
        $preset = CoverDesign::preset(self::payload($this->text($body)));
        if ($preset === null) {
            throw new AiFailure('request_failed', 'Could not distil a style combination.');
        }
        return $preset;
    }

    /**
     * The books of a set as the plan and the themes read them, each with
     * its research.
     *
     * @param list<array{id: string, draft: array, brief: ?string}> $books
     * @return list<string>
     */
    private static function setBooks(array $books): array
    {
        $lines = [];
        foreach ($books as $index => $book) {
            $draft = $book['draft'];
            array_push($lines, '', 'Book ' . ($index + 1) . ' (bookId: ' . $book['id'] . ')',
                'Title: ' . $draft['title'],
                'Subtitle: ' . ($draft['subtitle'] ?? ''),
                'Author(s): ' . implode(', ', $draft['authors']),
                'Series: ' . trim((string) ($draft['seriesName'] ?? '')) . (($draft['seriesIndex'] ?? null) === null ? '' : ' #' . self::seriesIndex($draft['seriesIndex'])),
                'Language: ' . ($draft['language'] ?? ''),
                'About, spoiler-free: ' . ($draft['description'] ?? ''));
            if (($book['brief'] ?? null) !== null && trim($book['brief']) !== '') {
                array_push($lines, 'Research brief: ' . trim($book['brief']));
            }
        }
        return $lines;
    }

    /** The draft as the app describes it to the model. */
    public static function describe(array $draft): string
    {
        $identifiers = [];
        foreach ($draft['identifiers'] as $key => $value) {
            $identifiers[] = $key . '=' . $value;
        }
        $lines = [
            'Title: ' . $draft['title'],
            'Subtitle: ' . ($draft['subtitle'] ?? ''),
            'Authors: ' . implode(', ', $draft['authors']),
            'Sort author: ' . ($draft['sortAuthor'] ?? ''),
            'Series: ' . ($draft['seriesName'] ?? ''),
            'Series number: ' . self::seriesIndex($draft['seriesIndex']),
            'Language: ' . ($draft['language'] ?? ''),
            'Publisher: ' . ($draft['publisher'] ?? ''),
            'Published year/date: ' . ($draft['publishedDate'] ?? ''),
            'ISBN: ' . ($draft['isbn'] ?? ''),
            'ISBN candidates from identifiers: ' . implode(', ', self::isbnCandidates($draft)),
            'Tags: ' . implode(', ', $draft['tags']),
            'About: ' . ($draft['description'] ?? ''),
            'Identifiers: ' . implode(', ', $identifiers),
        ];
        return implode("\n", $lines) . "\n";
    }

    /** MetadataPayload.toDraft: what the model left empty keeps the editor's title, authors, language and ISBN. */
    private static function preview(array $payload, array $draft): array
    {
        $clean = Fields::sanitize($payload);
        $year = $clean['publishedDate'] === null ? null
            : (preg_match('/\b(\d{4})\b/', $clean['publishedDate'], $match) === 1 ? $match[1] : $clean['publishedDate']);
        $tags = [];
        foreach ($clean['tags'] as $tag) {
            $tags[mb_strtolower($tag)] ??= $tag;
        }
        return [
            'title' => $clean['title'] !== '' ? $clean['title'] : $draft['title'],
            'subtitle' => $clean['subtitle'],
            'authors' => $clean['authors'] !== [] ? $clean['authors'] : $draft['authors'],
            'sortAuthor' => $clean['sortAuthor'],
            'language' => $clean['language'] ?? $draft['language'],
            'publisher' => $clean['publisher'],
            'publishedDate' => $year,
            'description' => AboutHtml::clean($clean['description']),
            'tags' => array_values($tags),
            'isbn' => self::isbn($clean['isbn']) ?? self::isbn($draft['isbn']) ?? (self::isbnCandidates($draft)[0] ?? null),
            'identifiers' => $draft['identifiers'],
            'seriesName' => $clean['seriesName'],
            'seriesIndex' => $clean['seriesIndex'],
        ];
    }

    private static function responsesBody(string $instructions, string $user, string $schemaName, array $schema): array
    {
        return [
            'instructions' => $instructions,
            'input' => [['role' => 'user', 'content' => [['type' => 'input_text', 'text' => $user]]]],
            'tools' => [['type' => 'web_search']],
            'tool_choice' => 'auto',
            'text' => ['format' => ['type' => 'json_schema', 'name' => $schemaName, 'strict' => true, 'schema' => $schema]],
        ];
    }

    /** The JSON object in the answer, also when the model wrapped it in a code fence. */
    private static function payload(array $response): ?array
    {
        $text = OpenAi::outputText($response);
        if ($text === null) {
            return null;
        }
        $text = trim($text);
        if (str_starts_with($text, '```')) {
            $text = trim((string) preg_replace(['/^```(?:json)?/', '/```$/'], '', $text));
        }
        $decoded = json_decode($text, true);
        return is_array($decoded) && !array_is_list($decoded) ? $decoded : null;
    }

    private static function metadataSchema(): array
    {
        $nullable = static fn (string $type): array => ['type' => [$type, 'null']];
        $properties = [
            'title' => ['type' => 'string'],
            'subtitle' => $nullable('string'),
            'authors' => ['type' => 'array', 'items' => ['type' => 'string']],
            'sortAuthor' => $nullable('string'),
            'language' => $nullable('string'),
            'publisher' => $nullable('string'),
            'publishedDate' => $nullable('string'),
            'description' => $nullable('string'),
            'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
            'isbn' => $nullable('string'),
            'seriesName' => $nullable('string'),
            'seriesIndex' => $nullable('number'),
        ];
        return ['type' => 'object', 'additionalProperties' => false, 'properties' => $properties, 'required' => array_keys($properties)];
    }

    private static function batchSchema(bool $brief = false): array
    {
        $book = self::metadataSchema();
        $book['properties'] = ['id' => ['type' => 'string']] + $book['properties'] + ($brief ? ['brief' => ['type' => ['string', 'null']]] : []);
        $book['required'] = array_keys($book['properties']);
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => ['books' => ['type' => 'array', 'items' => $book]],
            'required' => ['books'],
        ];
    }

    private static function coverSearchSchema(): array
    {
        $nullable = ['type' => ['string', 'null']];
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'covers' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => ['imageUrl' => ['type' => 'string'], 'pageUrl' => $nullable, 'source' => $nullable, 'edition' => $nullable],
                        'required' => ['imageUrl', 'pageUrl', 'source', 'edition'],
                    ],
                ],
            ],
            'required' => ['covers'],
        ];
    }

    /** @return list<string> */
    private static function isbnCandidates(array $draft): array
    {
        $values = [(string) ($draft['isbn'] ?? '')];
        foreach ($draft['identifiers'] as $value) {
            $values[] = (string) $value;
        }
        $found = [];
        foreach ($values as $value) {
            $isbn = self::isbn($value);
            if ($isbn !== null && !in_array($isbn, $found, true)) {
                $found[] = $isbn;
            }
        }
        return $found;
    }

    private static function isbn(?string $value): ?string
    {
        return $value === null || trim($value) === '' ? null : EpubParser::extractIsbn($value);
    }

    private static function clean(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function seriesIndex(mixed $value): string
    {
        if (!is_float($value) && !is_int($value)) {
            return '';
        }
        return floor((float) $value) === (float) $value ? (string) (int) $value : rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
    }
}

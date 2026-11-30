<?php

declare(strict_types=1);

namespace Foliore\Ai;

use Foliore\Epub\EpubParser;
use Foliore\Metadata\Fields;

/**
 * The app's AI features with an OpenAI API key (OpenAiApiService): a preview
 * of a book's details checked on the web, covers found on the web, and new
 * covers drawn in two styles. The instructions and answer formats are the
 * app's, so both give the same kind of results.
 */
final class AiService
{
    public const MAX_FOUND_COVERS = 6;
    public const MIN_COVER_WIDTH = 240;
    public const MIN_COVER_HEIGHT = 340;

    private const METADATA_INSTRUCTIONS = <<<'TEXT'
        You help Foliore prepare clean EPUB metadata.
        Return only JSON matching the schema.
        Do not invent bibliographic facts. If a field is unknown, preserve the current value or return null.
        The description/about field must be elegant, brief, and spoiler-free: do not reveal endings, twists, deaths, secret identities, or late-story revelations.
        Write the description/about with literary quality in the book's general tone and register, using the title, author, existing description, tags, and language as cues. Avoid generic marketing copy, hype, melodrama, cringe, or embarrassing phrasing.
        If there is not enough reliable context to write a genuinely good description/about, preserve the current description or return null. Never fill the field with vague catalog copy, stock phrases, or a generic "invites the reader" summary.
        When the current EPUB metadata is incomplete, ambiguous, missing ISBN, or lacks enough context for the about field, use web search to verify public bibliographic facts from reliable sources before filling fields.
        Prefer publisher, author, library, ISBN registry, Open Library, WorldCat, or other reputable book pages. Do not copy copyrighted blurbs; synthesize a short original about text.
        publishedDate must be only a four-digit year when known.
        Generate natural-language fields in the EPUB language, especially description/about and tags. If the language field is present, use that language. If it is missing, infer it and return an ISO 639 language code.
        Inspect isbn and every identifier. If any identifier is an ISBN-10 or ISBN-13, return it in isbn.
        Answer with a single JSON object with these keys: title, subtitle, authors, sortAuthor, language, publisher, publishedDate, description, tags, isbn, seriesName, seriesIndex.
        TEXT;

    public function __construct(private readonly OpenAi $openAi)
    {
    }

    /**
     * The book's details as the AI fills and corrects them, from the editor's
     * draft (Fields::sanitize); nothing is saved.
     *
     * @throws AiFailure
     */
    public function metadataPreview(array $draft, string $prompt): array
    {
        $user = $prompt . "\n\nCurrent EPUB metadata:\n" . self::describe($draft);
        $answer = $this->openAi->response(self::responsesBody(self::METADATA_INSTRUCTIONS, $user, 'foliore_metadata', self::metadataSchema()));
        $payload = self::payload($answer);
        if ($payload === null || !is_string($payload['title'] ?? null)) {
            throw new AiFailure('request_failed', 'Empty metadata response');
        }
        return self::preview($payload, $draft);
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
        $payload = self::payload($this->openAi->response(self::responsesBody($instructions, $user, 'foliore_cover_search', self::coverSearchSchema())));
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

    /** A found image is used only when it looks like a cover: big enough and taller than wide. */
    public static function usableCover(string $bytes): bool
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
        return $ratio >= 1.15 && $ratio <= 2.0;
    }

    /**
     * One new cover in the given style, as PNG bytes, and the prompt it was
     * drawn from (kept with the cover as the series' visual reference).
     *
     * @param array{title: string, style: string, prompt: string}|null $reference
     * @return array{bytes: string, prompt: string}
     * @throws AiFailure
     */
    public function generateCover(array $draft, string $prompt, string $style, ?array $reference): array
    {
        $lines = [
            $prompt,
            '',
            'Book:',
            'Title: ' . $draft['title'],
            'Author(s): ' . implode(', ', $draft['authors']),
            'Series: ' . ($draft['seriesName'] ?? ''),
            'About, spoiler-free: ' . ($draft['description'] ?? ''),
            'Target style for this option: ' . $style,
            'Create one finished ebook cover image in a strict 2:3 vertical ratio.',
            'Avoid tiny illegible lettering. Prefer a polished cover-ready composition.',
        ];
        if ($reference !== null) {
            array_push($lines, '', 'Series visual reference to follow in spirit, without copying:',
                'Reference book: ' . $reference['title'], 'Reference style: ' . $reference['style'], 'Reference prompt: ' . $reference['prompt']);
        }
        $final = implode("\n", $lines) . "\n";
        return ['bytes' => $this->openAi->image($final), 'prompt' => $final];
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
            'description' => $clean['description'],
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
            'reasoning' => ['effort' => 'low'],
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

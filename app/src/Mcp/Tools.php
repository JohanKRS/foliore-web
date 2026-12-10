<?php

declare(strict_types=1);

namespace Foliore\Mcp;

use Foliore\Ai\AboutHtml;
use Foliore\Ai\AiSettings;
use Foliore\Ai\CoverDesign;
use Foliore\Ai\CoverDownload;
use Foliore\Ai\MetadataStandard;
use Foliore\Api\Guard;
use Foliore\App;
use Foliore\Background\Heartbeat;
use Foliore\Background\Jobs;
use Foliore\Background\Spawn;
use Foliore\Epub\CoverImage;
use Foliore\Epub\EpubArchive;
use Foliore\Epub\PreparedEpub;
use Foliore\Epub\TextSample;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Library\Books;
use Foliore\Library\Reading;
use Foliore\Metadata\Languages;
use Foliore\Metadata\Text;
use Foliore\Security\Sessions;
use Foliore\Sharing\PageText;
use Foliore\Storage\BlobStore;
use Foliore\Storage\TempFiles;

/**
 * What an assistant can do over MCP with the account's library: find books,
 * read and change their details, look at and set their covers, and ask
 * Foliore's own AI (with the account's keys) to fill in a book's details,
 * draw new covers or find published ones. Every change goes through the
 * app's own API routes, as this account, with the same checks the page has;
 * covers are drawn in the app's own conversations, so the person sees them
 * in Conversations and in the book's covers, and can go on there.
 */
final class Tools
{
    public const INSTRUCTIONS = 'Foliore is the person\'s private e-book library (EPUB), on their own server. These tools work on one account\'s library: '
        . 'find books (list_books), read a book\'s details and cover (get_book), change the details (update_book, update_books), mark them read, abandoned or unread (set_reading) '
        . 'and set covers (list_covers, use_cover, set_cover; add_covers adds pictures to a book\'s covers without using them). replace_file swaps a book\'s EPUB for a better edition, keeping its details, cover and reading. Write details the way Foliore does: metadata_standard gives the rules and the tags this library uses. '
        . 'Foliore\'s own AI, with the AI key the person added in Foliore\'s Settings (covers are drawn by OpenAI or Gemini), can also do it: '
        . 'fill_details researches a book and fills in every field to that standard, generate_covers has Foliore\'s cover designer draw new covers, '
        . 'and find_covers looks for the published covers on the web. Each takes from 30 seconds to a few minutes and uses the person\'s credits, '
        . 'so call them when asked or clearly useful. Nothing changes in a book until update_book, use_cover or set_cover (or fill_details with apply). '
        . 'Covers drawn are kept in the book\'s cover history and in the app\'s Conversations, where the person can keep working on them. '
        . 'When a call ends before the work does, the work goes on on the server: call check_request with the request_id it gave.';

    /** Tools that wait for the AI, answered as a stream that keeps the connection open. */
    private const LONG = ['fill_details', 'generate_covers', 'find_covers'];
    /** What the AI is shown with a book's cover, and what the assistant gets: enough to judge a cover. */
    private const PREVIEW_WIDTH = 512;
    private const PREVIEW_HEIGHT = 768;
    private const SMALL_WIDTH = 256;
    private const SMALL_HEIGHT = 384;
    /** Covers of the history shown as previews in one answer, at most. */
    private const MAX_PREVIEWS = 12;
    /** Covers found on the web that are downloaded and checked in one call. */
    private const MAX_FOUND = 6;
    /** Books of the library chosen as the style of a book's details. */
    private const MAX_STYLE_BOOKS = 6;
    /** The largest EPUB replace_file downloads or takes: it is held in memory while it goes up. */
    private const MAX_REPLACEMENT_BYTES = 64 * 1024 * 1024;
    /** Pictures add_covers adds in one call, the ones in a ZIP included, and the largest ZIP it takes. */
    private const MAX_ADDED = 12;
    private const MAX_ZIP_BYTES = 48 * 1024 * 1024;
    /** Entries of a ZIP looked at, at most (its folders and other files included). */
    private const MAX_ZIP_ENTRIES = 500;
    /** Previews of the pictures added shown in add_covers' answer. */
    private const MAX_ADDED_PREVIEWS = 4;
    /** How long add_covers goes on downloading before it answers with what it has. */
    private const ADD_SECONDS = 75;
    private const ANY_FILE = 'image/jpeg,image/png,image/webp,application/zip;q=0.9,*/*;q=0.5';
    private const SERVER = ['REMOTE_ADDR', 'HTTP_HOST', 'SCRIPT_NAME', 'HTTPS', 'SERVER_PORT', 'HTTP_X_FORWARDED_PROTO'];
    /** Details an assistant may change, by their names here and in the app. */
    private const FIELDS = [
        'title' => 'title', 'subtitle' => 'subtitle', 'authors' => 'authors', 'sort_author' => 'sortAuthor', 'series_name' => 'seriesName',
        'series_index' => 'seriesIndex', 'language' => 'language', 'publisher' => 'publisher', 'published_date' => 'publishedDate',
        'description' => 'description', 'tags' => 'tags', 'isbn' => 'isbn',
    ];
    private const MISSING = ['authors', 'description', 'cover', 'tags', 'series', 'language', 'publisher', 'published_date', 'isbn', 'sort_author'];
    private const READING = ['unread', 'reading', 'read', 'abandoned'];

    /** @var array<string, array<string, mixed>>|null the reading activity of the books list_books read, by id */
    private ?array $activity = null;

    /**
     * @param array{idHash: string, userId: string, csrf: string, token: string, vault: ?string, kind: string} $session
     */
    public function __construct(private readonly App $app, public readonly Request $origin, private readonly array $session)
    {
    }

    /** Calls that wait for the AI, so their answer must be streamed. */
    public static function isLong(mixed $message): bool
    {
        if (!is_array($message) || ($message['method'] ?? '') !== 'tools/call') {
            return false;
        }
        $name = $message['params']['name'] ?? '';
        if ($name === 'check_request') {
            return (int) ($message['params']['arguments']['wait_seconds'] ?? 0) > 0;
        }
        return in_array($name, self::LONG, true);
    }

    public static function definitions(): array
    {
        $read = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
        $write = ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
        $ai = ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => true];
        $bookId = ['type' => 'string', 'pattern' => '^[A-Za-z0-9._-]{1,64}$', 'description' => 'The book\'s id, from list_books.'];
        $text = static fn (int $max, string $description): array => ['type' => ['string', 'null'], 'maxLength' => $max, 'description' => $description];
        $names = static fn (string $description): array => ['type' => ['array', 'null'], 'items' => ['type' => 'string', 'maxLength' => 500], 'maxItems' => 24, 'description' => $description];
        $fields = [
            'title' => ['type' => 'string', 'maxLength' => 1000, 'description' => 'The published title, without the series, number or author.'],
            'subtitle' => $text(1000, 'Only a published subtitle, never the series. null clears it.'),
            'authors' => $names('Full names, one person each, spelled the same in every book by them.'),
            'sort_author' => $text(500, 'The first author as "Surname, Given names".'),
            'series_name' => $text(500, 'The series as its publisher names it, the same in every book of it. null takes the book out of its series.'),
            'series_index' => ['type' => ['number', 'null'], 'minimum' => 0, 'maximum' => 9999, 'description' => 'The book\'s number in the series.'],
            'language' => $text(64, 'The book\'s own language, a BCP 47 tag such as "en", "pt-BR" or "fr".'),
            'publisher' => $text(500, 'The imprint\'s usual name, without "Ltda", "Inc." and the like.'),
            'published_date' => $text(64, 'The year, or a full date (YYYY-MM-DD).'),
            'description' => $text(20000, 'The About text (back-cover blurb), plain text or simple HTML (p, em, strong, br).'),
            'tags' => $names('1 to 3 genres then at most 3 subjects, as Thema category names (metadata_standard).'),
            'isbn' => $text(64, 'ISBN-13 or ISBN-10, digits only.'),
        ];
        $references = static fn (int $max, string $description): array => ['type' => 'array', 'items' => $bookId, 'maxItems' => $max, 'description' => $description];
        // A file attached to the chat, as ChatGPT passes one to the fields named in _meta["openai/fileParams"]: a temporary download link.
        $file = static fn (string $description): array => ['type' => 'object', 'description' => $description, 'properties' => [
            'download_url' => ['type' => 'string', 'description' => 'A temporary https link to the file.'],
            'file_id' => ['type' => 'string'],
            'mime_type' => ['type' => 'string'],
            'file_name' => ['type' => 'string'],
        ], 'required' => ['download_url', 'file_id']];
        $sandbox = 'A picture you drew in this chat yourself usually can\'t be passed (it is only a path in your own sandbox): ask the person to attach it to the chat, '
            . 'or call add_covers with only book_id for a link that opens the book in Foliore, where they paste or drop it.';
        $requestNote = 'If the work is still running when this call has to answer, the answer has a request_id for check_request.';
        return [
            ['name' => 'list_books', 'title' => 'List books', 'annotations' => $read,
                'description' => 'The books in the library (not the Trash), newest first unless sorted otherwise: id, title, authors, series and number, language, tags, which details are filled in and where the person is with it (reading: unread, reading, read or abandoned). No covers or text.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'query' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Words to look for in titles, subtitles, authors, series, tags and ISBNs (accents and case don\'t matter).'],
                    'series' => ['type' => 'string', 'maxLength' => 500, 'description' => 'Only the books of this series, by its name.'],
                    'missing' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => self::MISSING], 'description' => 'Only books lacking any of these.'],
                    'reading' => ['type' => 'string', 'enum' => self::READING, 'description' => 'Only the books unread, being read, read or abandoned (started and left).'],
                    'sort' => ['type' => 'string', 'enum' => ['imported', 'title', 'author', 'series'], 'description' => 'imported (default) is the newest first; series is by series, then number.'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => 'Default 50.'],
                    'offset' => ['type' => 'integer', 'minimum' => 0],
                ]]],
            ['name' => 'get_book', 'title' => 'Get book', 'annotations' => $read,
                'description' => 'Every detail of one book (with the person\'s rating, 1 to 5 stars, or null, and their reading: unread, reading, read or abandoned, how far and when) and a preview of its cover. With include_text_sample, also a passage from the middle of the book, to hear the author\'s voice (for the About text).',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'book_id' => $bookId,
                    'include_cover' => ['type' => 'boolean', 'description' => 'Default true.'],
                    'include_text_sample' => ['type' => 'boolean', 'description' => 'Default false.'],
                ], 'required' => ['book_id']]],
            ['name' => 'update_book', 'title' => 'Update book', 'annotations' => $write,
                'description' => 'Changes a book\'s details. Only the fields given change; null clears one. Follow metadata_standard so the library stays alike.',
                'inputSchema' => ['type' => 'object', 'properties' => ['book_id' => $bookId] + $fields, 'required' => ['book_id']]],
            ['name' => 'update_books', 'title' => 'Update books', 'annotations' => $write,
                'description' => 'Gives several books the same details at once, as the app\'s Edit together: the fields given change in every book. With series_index_start, the books are numbered from it in the order given.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'book_ids' => ['type' => 'array', 'items' => $bookId, 'minItems' => 1, 'maxItems' => 200, 'description' => 'The books, in series order when numbering them.'],
                    'authors' => $fields['authors'], 'sort_author' => $fields['sort_author'], 'language' => $fields['language'],
                    'publisher' => $fields['publisher'], 'tags' => $fields['tags'], 'series_name' => $fields['series_name'],
                    'series_index_start' => ['type' => 'number', 'minimum' => 0, 'maximum' => 9999, 'description' => 'The first book\'s number; the next ones count up by one.'],
                ], 'required' => ['book_ids']]],
            ['name' => 'set_reading', 'title' => 'Set reading', 'annotations' => $write,
                'description' => 'Marks books read, abandoned (started and left: they keep their place, and reading on takes the mark away) or unread (their progress and place go, so they open from the start), as the ✓ after a title in the library does.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'book_ids' => ['type' => 'array', 'items' => $bookId, 'minItems' => 1, 'maxItems' => 200],
                    'reading' => ['type' => 'string', 'enum' => ['read', 'abandoned', 'unread']],
                ], 'required' => ['book_ids', 'reading']]],
            ['name' => 'metadata_standard', 'title' => 'Metadata standard', 'annotations' => $read,
                'description' => 'How Foliore fills in a book\'s details: the rules its own AI follows (Thema tags, BCP 47 languages, names, series, the About text), in the language this account chose for tags and About, with the tags already used in this library.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()]],
            ['name' => 'fill_details', 'title' => 'Fill in details with AI', 'annotations' => $ai,
                'description' => 'Foliore\'s AI researches the book on the web, reads a passage of it and fills in every detail to the standard: title, authors, series, language, publisher, year, tags, ISBN and About. '
                    . 'Returns the preview and what would change; nothing is saved unless apply is true (or update_book is called with it). ' . $requestNote,
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'book_id' => $bookId,
                    'notes' => ['type' => 'string', 'maxLength' => CoverDesign::MAX_NOTES, 'description' => 'What the AI should know or do, in any language; it comes before everything else.'],
                    'style_book_ids' => $references(self::MAX_STYLE_BOOKS, 'Books of the library whose details are the model to follow (other books of the series, say).'),
                    'apply' => ['type' => 'boolean', 'description' => 'Save the preview in the book. Default false.'],
                ], 'required' => ['book_id']]],
            ['name' => 'generate_covers', 'title' => 'Generate covers', 'annotations' => $ai,
                'description' => 'Foliore\'s cover designer draws new covers for a book: it researches the book, chooses a different idea for each version, draws it and checks it. '
                    . 'Returns each version with a cover_id and a preview; use_cover makes one the book\'s cover. They are also kept in the book\'s cover history and in the app\'s Conversations. '
                    . 'Each version takes about one to three minutes. ' . $requestNote,
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'book_id' => $bookId,
                    'versions' => ['type' => 'integer', 'minimum' => 1, 'maximum' => CoverDesign::MAX_VERSIONS, 'description' => 'How many different covers. Default 2.'],
                    'aspect_ratio' => ['type' => 'string', 'enum' => array_keys(CoverDesign::RATIOS),
                        'description' => 'Width to height: 5:8 (ebook), 2:3 (printed book), 3:4 (e-reader screen) or 1:1. Default 2:3. Image models before GPT Image 2 draw only 2:3 and 1:1.'],
                    'style_tags' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_keys(CoverDesign::TAGS)], 'maxItems' => 6, 'description' => 'Looks to go for. None leaves it to the designer.'],
                    'notes' => ['type' => 'string', 'maxLength' => CoverDesign::MAX_NOTES, 'description' => 'What the covers should show or avoid, in any language.'],
                    'series_look_book_ids' => $references(CoverDesign::MAX_REFERENCES, 'Other books of the library whose covers the new ones must look like (a series). Without them, the covers are new and the library\'s are not looked at.'),
                ], 'required' => ['book_id']]],
            ['name' => 'find_covers', 'title' => 'Find covers', 'annotations' => $ai,
                'description' => 'Foliore\'s AI looks for the book\'s published covers on the web; the ones that are real cover images are downloaded and returned with a cover_id and a preview, for use_cover. ' . $requestNote,
                'inputSchema' => ['type' => 'object', 'properties' => ['book_id' => $bookId], 'required' => ['book_id']]],
            ['name' => 'check_request', 'title' => 'Check request', 'annotations' => $read,
                'description' => 'The result of a fill_details, generate_covers or find_covers call that answered before its work ended, by the request_id it gave. With wait_seconds, waits for it (as long as this server lets a call last). '
                    . 'Covers stay in the book\'s cover history; other results stay about 15 minutes.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'request_id' => ['type' => 'string', 'maxLength' => 200],
                    'wait_seconds' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 600, 'description' => 'Default 0.'],
                ], 'required' => ['request_id']]],
            ['name' => 'list_covers', 'title' => 'List covers', 'annotations' => $read,
                'description' => 'Every cover the book has had (its cover history, newest first): where it came from (original, uploaded, found, generated, enhanced), its theme, when, and whether it is the current one, with small previews.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'book_id' => $bookId,
                    'include_previews' => ['type' => 'boolean', 'description' => 'Default true (the newest ' . self::MAX_PREVIEWS . ').'],
                ], 'required' => ['book_id']]],
            ['name' => 'use_cover', 'title' => 'Use cover', 'annotations' => $write,
                'description' => 'Makes a cover the book\'s cover: one from generate_covers, find_covers or list_covers, by its cover_id. The one it replaces stays in the cover history.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'book_id' => $bookId,
                    'cover_id' => ['type' => 'string', 'maxLength' => 100],
                ], 'required' => ['book_id', 'cover_id']]],
            ['name' => 'set_cover', 'title' => 'Set cover', 'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => true],
                'description' => 'Makes a picture the book\'s cover: from a public https address (a download link from another app works), given as base64 or attached to this chat. '
                    . 'JPEG, PNG, WebP or GIF, up to 8 MB. The one it replaces stays in the cover history. To offer pictures without using one, add_covers. ' . $sandbox,
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'book_id' => $bookId,
                    'image_url' => ['type' => 'string', 'maxLength' => 2048, 'description' => 'A public https address of the picture.'],
                    'image_data' => ['type' => 'string', 'description' => 'Instead: the picture as base64, or as a data URL (data:image/jpeg;base64,...).'],
                    'file' => $file('Instead: the picture attached to this chat.'),
                ], 'required' => ['book_id']],
                '_meta' => ['openai/fileParams' => ['file']]],
            ['name' => 'add_covers', 'title' => 'Add covers', 'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => true],
                'description' => 'Adds pictures to a book\'s covers (its cover history, as sent ones) without changing its cover: the person picks one in Foliore, or use_cover makes one the cover. '
                    . 'Each from a public https address (a download link from another app works), given as base64 or attached to this chat; a ZIP adds every picture in it. '
                    . 'JPEG, PNG, WebP or GIF, up to 8 MB each, ' . self::MAX_ADDED . ' in a call at most. ' . $sandbox
                    . ' With nothing to add, the answer is that link, for the person.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'book_id' => $bookId,
                    'image_urls' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 2048], 'maxItems' => self::MAX_ADDED,
                        'description' => 'Public https addresses of the pictures, or of a ZIP of them.'],
                    'image_data' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 4,
                        'description' => 'Pictures as base64, or as data URLs (data:image/jpeg;base64,...).'],
                    'files' => ['type' => 'array', 'items' => $file('A picture, or a ZIP of them, attached to this chat.'), 'maxItems' => self::MAX_ADDED,
                        'description' => 'Pictures, or ZIPs of them, attached to this chat.'],
                ], 'required' => ['book_id']],
                '_meta' => ['openai/fileParams' => ['files']]],
            ['name' => 'replace_file', 'title' => 'Replace file', 'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => true],
                'description' => 'Replaces a book\'s EPUB with another edition of the same book (a well made one for a badly made one, say a public-domain book from Standard Ebooks): '
                    . 'its text becomes the new file\'s, and its details, cover, rating and reading stay; where the person is and their bookmarks are found again in the new text. '
                    . 'The old file stays in the book\'s original files, in the app. Devices that keep the library (Foliore for Kindle) download the new one at their next sync. '
                    . 'From a public https address of the EPUB, given as base64 or attached to this chat; EPUB only, up to ' . intdiv(self::MAX_REPLACEMENT_BYTES, 1024 * 1024) . ' MB.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'book_id' => $bookId,
                    'file_url' => ['type' => 'string', 'maxLength' => 2048, 'description' => 'A public https address of the EPUB file.'],
                    'file_data' => ['type' => 'string', 'description' => 'Instead: the EPUB as base64.'],
                    'file' => $file('Instead: the EPUB attached to this chat.'),
                ], 'required' => ['book_id']],
                '_meta' => ['openai/fileParams' => ['file']]],
        ];
    }

    /** One tools/call: the tool's result, a failed one when it couldn't be done. */
    public function call(array $params, ?\Closure $keepalive): array
    {
        $name = $params['name'] ?? null;
        $args = $params['arguments'] ?? [];
        if (!is_string($name) || !in_array($name, array_column(self::definitions(), 'name'), true)) {
            throw new UnknownTool();
        }
        if (!is_array($args)) {
            return self::failed('arguments must be an object.');
        }
        $keepalive ??= static function (?string $what = null): void {
        };
        try {
            return match ($name) {
                'list_books' => $this->listBooks($args),
                'get_book' => $this->getBook($args),
                'update_book' => $this->updateBook($args),
                'update_books' => $this->updateBooks($args),
                'set_reading' => $this->setReading($args),
                'metadata_standard' => $this->metadataStandard(),
                'fill_details' => $this->fillDetails($args, $keepalive),
                'generate_covers' => $this->generateCovers($args, $keepalive),
                'find_covers' => $this->findCovers($args, $keepalive),
                'check_request' => $this->checkRequest($args, $keepalive),
                'list_covers' => $this->listCovers($args),
                'use_cover' => $this->useCover($args),
                'set_cover' => $this->setCover($args),
                'add_covers' => $this->addCovers($args),
                'replace_file' => $this->replaceFile($args),
            };
        } catch (HttpError $error) {
            return self::failed(self::explain($error));
        }
    }

    // --- The library ---------------------------------------------------------

    private function listBooks(array $args): array
    {
        $limit = self::integer($args, 'limit', 50, 1, 200);
        $offset = self::integer($args, 'offset', 0, 0, PHP_INT_MAX);
        $words = preg_split('/\s+/u', Text::fold(self::text($args, 'query', 200) ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $series = self::text($args, 'series', 500);
        $missing = $args['missing'] ?? [];
        if (!is_array($missing) || array_diff($missing, self::MISSING) !== []) {
            throw new HttpError(422, 'invalid_field', 'missing must list some of: ' . implode(', ', self::MISSING) . '.');
        }
        $sort = $args['sort'] ?? 'imported';
        if (!in_array($sort, ['imported', 'title', 'author', 'series'], true)) {
            throw new HttpError(422, 'invalid_field', 'sort must be imported, title, author or series.');
        }
        $reading = $args['reading'] ?? null;
        if ($reading !== null && !in_array($reading, self::READING, true)) {
            throw new HttpError(422, 'invalid_field', 'reading must be one of: ' . implode(', ', self::READING) . '.');
        }
        $shelf = (new Books($this->app->pdo()))->shelf(true);
        $this->activity = $this->readingOf($shelf);
        $books = array_values(array_filter($shelf, function (array $item) use ($words, $series, $missing, $reading): bool {
            $m = $item['metadata'];
            if ($reading !== null && Reading::status($this->activity[$item['book']['id']] ?? null) !== $reading) {
                return false;
            }
            if ($series !== null && Text::fold((string) $m['seriesName']) !== Text::fold($series)) {
                return false;
            }
            $haystack = Text::fold(implode(' ', [$m['title'], $m['subtitle'] ?? '', implode(' ', $m['authors']), $m['seriesName'] ?? '', implode(' ', $m['tags']), $m['isbn'] ?? '']));
            foreach ($words as $word) {
                if (!str_contains($haystack, $word)) {
                    return false;
                }
            }
            if ($missing === []) {
                return true;
            }
            foreach ($missing as $field) {
                if (self::lacks($item, $field)) {
                    return true;
                }
            }
            return false;
        }));
        $key = static fn (array $item): string => match ($sort) {
            'title' => Text::fold((string) $item['metadata']['title']),
            'author' => Text::fold((string) ($item['metadata']['sortAuthor'] ?? $item['metadata']['authors'][0] ?? '')) . "\0" . Text::fold((string) $item['metadata']['title']),
            'series' => Text::fold((string) ($item['metadata']['seriesName'] ?? "\u{10FFFF}")) . "\0" . sprintf('%012.3f', (float) ($item['metadata']['seriesIndex'] ?? 9999)),
            default => '',
        };
        if ($sort !== 'imported') {
            usort($books, static fn (array $a, array $b): int => strcmp($key($a), $key($b)));
        }
        return self::result([
            'total' => count($books),
            'has_more' => $offset + $limit < count($books),
            'books' => array_map(fn (array $item): array => $this->brief($item), array_slice($books, $offset, $limit)),
        ]);
    }

    private function getBook(array $args): array
    {
        $item = $this->book($args);
        $data = $this->describe($item);
        $content = [];
        if (($args['include_text_sample'] ?? false) === true) {
            $data['text_sample'] = $this->sample($item);
        }
        if (($args['include_cover'] ?? true) !== false && $item['book']['coverImagePath'] !== null) {
            $cover = $this->bookCover($item);
            if ($cover !== null) {
                $content[] = $cover;
            }
        }
        return ['content' => [self::json($data), ...$content]];
    }

    private function updateBook(array $args): array
    {
        $item = $this->book($args);
        $draft = $item['metadata'];
        $changed = [];
        foreach (self::FIELDS as $name => $field) {
            if (!array_key_exists($name, $args)) {
                continue;
            }
            $draft[$field] = self::field($name, $args[$name]);
            $changed[] = $name;
        }
        if ($changed === []) {
            throw new HttpError(422, 'invalid_field', 'Give at least one field to change.');
        }
        $saved = $this->data($this->api('POST', 'books/update', ['id' => $item['book']['id'], 'metadata' => $draft]));
        return self::result(['updated' => $changed, 'book' => $this->describe($this->reload((string) $saved['book']['id']))]);
    }

    private function updateBooks(array $args): array
    {
        $ids = $args['book_ids'] ?? null;
        if (!is_array($ids) || $ids === [] || count($ids) > 200) {
            throw new HttpError(422, 'invalid_field', 'book_ids must list 1 to 200 books.');
        }
        foreach ($ids as $id) {
            $this->book(['book_id' => $id]);
        }
        $patch = [];
        foreach (['authors' => 'authors', 'sort_author' => 'sortAuthor', 'language' => 'language', 'publisher' => 'publisher', 'tags' => 'tags', 'series_name' => 'seriesName'] as $name => $field) {
            if (array_key_exists($name, $args) && $args[$name] !== null) {
                $patch[$field] = self::field($name, $args[$name]);
            }
        }
        if (array_key_exists('series_index_start', $args)) {
            $patch['seriesIndexStart'] = self::field('series_index', $args['series_index_start']);
        }
        if ($patch === []) {
            throw new HttpError(422, 'invalid_field', 'Give at least one field to change.');
        }
        $done = $this->data($this->api('POST', 'books/update-batch', ['ids' => array_values($ids), 'patch' => $patch]));
        return self::result(['updated' => (int) $done['updated'], 'books' => array_map(fn (string $id): array => $this->brief($this->reload($id)), array_values(array_unique($ids)))]);
    }

    private function setReading(array $args): array
    {
        $ids = $args['book_ids'] ?? null;
        if (!is_array($ids) || $ids === [] || count($ids) > 200) {
            throw new HttpError(422, 'invalid_field', 'book_ids must list 1 to 200 books.');
        }
        $status = $args['reading'] ?? null;
        if (!in_array($status, ['read', 'abandoned', 'unread'], true)) {
            throw new HttpError(422, 'invalid_field', 'reading must be read, abandoned or unread.');
        }
        foreach ($ids as $id) {
            $this->book(['book_id' => $id]);
        }
        $ids = array_values(array_unique($ids));
        $this->data($this->api('POST', 'reading/status', ['ids' => $ids, 'status' => $status]));
        return self::result(['books' => array_map(fn (string $id): array => ['id' => $id] + $this->readingDetails($this->reload($id)), $ids)]);
    }

    private function metadataStandard(): array
    {
        $settings = new AiSettings($this->app->settings());
        $language = $settings->textLanguage() === 'app' ? $this->language() : null;
        $tags = MetadataStandard::libraryTags(new Books($this->app->pdo()));
        $rules = MetadataStandard::instructions($language, $tags);
        $about = (new PageText($this->app->root, 'en'))->get('ai.metadataDefaultPrompt');
        return self::result([
            'rules' => $rules,
            'what_foliores_ai_is_asked' => $about,
            'about_html' => 'The About text may use simple HTML: p, em, strong and br; anything else is taken out.',
            'tags_language' => $language ?? 'each book\'s own language',
            'library_tags' => $tags,
        ]);
    }

    // --- Foliore's AI --------------------------------------------------------

    private function fillDetails(array $args, \Closure $keepalive): array
    {
        $item = $this->book($args);
        $id = (string) $item['book']['id'];
        $apply = ($args['apply'] ?? false) === true;
        $styles = $this->bookIds($args, 'style_book_ids', self::MAX_STYLE_BOOKS, [$id]);
        $run = $this->ai('ai/metadata', [
            'id' => $id,
            'metadata' => $item['metadata'],
            'prompt' => (new PageText($this->app->root, 'en'))->get('ai.metadataDefaultPrompt'),
            'notes' => self::text($args, 'notes', CoverDesign::MAX_NOTES) ?? '',
            'references' => $styles === [] ? null : $styles,
            'uiLanguage' => $this->language(),
        ], $keepalive);
        if (!$run['done']) {
            return $this->pending('job:' . $run['job'] . ':fill:' . $id . ':' . ($apply ? '1' : '0'), 'Foliore\'s AI is still filling in the details.');
        }
        return $this->filled($id, $run['data'], $apply);
    }

    /** The preview the AI made, what it would change, and the book once saved when asked. */
    private function filled(string $id, array $answer, bool $apply): array
    {
        $item = $this->reload($id);
        $preview = is_array($answer['preview'] ?? null) ? $answer['preview'] : [];
        $current = $item['metadata'];
        $draft = $current;
        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $preview)) {
                $draft[$field] = $preview[$field];
            }
        }
        $draft['identifiers'] = $current['identifiers'];
        $changes = [];
        foreach (self::FIELDS as $name => $field) {
            if (json_encode($draft[$field] ?? null) !== json_encode($current[$field] ?? null)) {
                $changes[] = $name;
            }
        }
        $out = ['preview' => self::snake(array_intersect_key($draft, array_flip(self::FIELDS))), 'would_change' => $changes, 'note' => $answer['note'] ?? null];
        if ($apply) {
            if ($changes !== []) {
                $this->data($this->api('POST', 'books/update', ['id' => $id, 'metadata' => $draft]));
            }
            $out = ['applied' => true, 'changed' => $changes, 'note' => $answer['note'] ?? null, 'book' => $this->describe($this->reload($id))];
        }
        return self::result($out);
    }

    private function generateCovers(array $args, \Closure $keepalive): array
    {
        $item = $this->book($args);
        $id = (string) $item['book']['id'];
        $versions = self::integer($args, 'versions', 2, 1, CoverDesign::MAX_VERSIONS);
        $tags = $args['style_tags'] ?? [];
        if (!is_array($tags) || count($tags) > 6 || array_diff($tags, array_keys(CoverDesign::TAGS)) !== []) {
            throw new HttpError(422, 'invalid_field', 'style_tags must list up to 6 of the tags in the tool\'s schema.');
        }
        $ratio = $args['aspect_ratio'] ?? CoverDesign::DEFAULT_RATIO;
        if (!is_string($ratio) || !isset(CoverDesign::RATIOS[$ratio])) {
            throw new HttpError(422, 'invalid_field', 'aspect_ratio must be one of ' . implode(', ', array_keys(CoverDesign::RATIOS)) . '.');
        }
        $looks = $this->bookIds($args, 'series_look_book_ids', CoverDesign::MAX_REFERENCES, [$id]);
        // The book's covers conversation goes on, as in the app, unless it is still busy with something else.
        $found = $this->data($this->api('POST', 'ai/conversations/find', ['kind' => 'covers', 'bookIds' => [$id]]))['conversation'] ?? null;
        $existing = is_array($found) && $found['status'] !== 'working' ? (string) $found['id'] : null;
        $started = $this->data($this->api('POST', 'ai/conversations/act', ($existing !== null ? ['id' => $existing] : ['kind' => 'covers', 'bookIds' => [$id]]) + [
            'action' => 'generate',
            'metadata' => $item['metadata'],
            'uiLanguage' => $this->language(),
            'versions' => $versions,
            'tags' => array_values($tags),
            'notes' => self::text($args, 'notes', CoverDesign::MAX_NOTES) ?? '',
            'ratio' => $ratio,
            'picked' => $looks,
        ]));
        $conversation = $started['conversation'];
        $round = (string) ($conversation['view']['options'][0]['round'] ?? '');
        if ($round === '') {
            throw new HttpError(500, 'server_error', 'The covers could not be asked for.');
        }
        if (is_array($started['kick'] ?? null) && $started['kick'] !== []) {
            // This server starts no separate process: the work runs here, while the call waits.
            $this->beating($keepalive, fn (): Response => $this->api('POST', 'ai/conversation-run', ['id' => $conversation['id']]));
        }
        return $this->covers($id, (string) $conversation['id'], $round, $keepalive, $this->deadline());
    }

    /** The versions of one round of a covers conversation, once drawn, or what is done so far when the deadline comes. */
    private function covers(string $bookId, string $conversation, string $round, \Closure $keepalive, int $deadline): array
    {
        while (true) {
            $view = $this->data($this->api('POST', 'ai/conversations/get', ['id' => $conversation]))['conversation']['view'] ?? null;
            if (!is_array($view)) {
                throw new HttpError(404, 'request_not_found', 'This request is no longer on the server.');
            }
            $options = array_values(array_filter($view['options'] ?? [], static fn (array $option): bool => ($option['round'] ?? null) === $round));
            if ($options === []) {
                throw new HttpError(404, 'request_not_found', 'This request is no longer on the server.');
            }
            $open = array_filter($options, static fn (array $option): bool => !in_array($option['state'], ['done', 'failed'], true));
            $stopped = $open !== [] && ($view['busy'] ?? null) === null && is_array($view['error'] ?? null);
            if ($open === [] || $stopped || time() >= $deadline) {
                break;
            }
            $keepalive('Drawing covers: ' . (count($options) - count($open)) . ' of ' . count($options) . ' ready.');
            usleep(1_500_000);
        }
        usort($options, static fn (array $a, array $b): int => $a['number'] <=> $b['number']);
        $versions = [];
        $content = [];
        foreach ($options as $option) {
            $candidate = is_array($option['candidate'] ?? null) ? $option['candidate'] : null;
            $entry = ['number' => $option['number'], 'state' => $option['state'], 'theme' => $option['theme']['name'] ?? null, 'idea' => $option['theme']['idea'] ?? null];
            if ($option['state'] === 'done' && $candidate !== null) {
                $entry['cover_id'] = 'c' . $candidate['id'] . (is_string($candidate['history'] ?? null) ? 'h' . $candidate['history'] : '');
                $review = is_array($candidate['review'] ?? null) ? $candidate['review'] : null;
                $entry['review'] = $review === null ? null : ['verdict' => $review['verdict'] ?? null, 'note' => $review['note'] ?? null];
                $entry['used'] = ($view['applied'] ?? null) === $candidate['id'];
                $preview = $this->candidatePreview($bookId, (string) $candidate['id']);
                if ($preview !== null) {
                    $content[] = ['type' => 'text', 'text' => 'Version ' . $option['number'] . ' (' . $entry['cover_id'] . '):'];
                    $content[] = $preview;
                }
            }
            $versions[] = $entry;
        }
        $open = array_filter($options, static fn (array $option): bool => !in_array($option['state'], ['done', 'failed'], true));
        $data = ['book_id' => $bookId, 'versions' => $versions];
        if ($open !== [] && !is_array($view['error'] ?? null)) {
            $data += ['status' => 'working', 'request_id' => 'covers:' . $conversation . ':' . $round,
                'note' => 'Still drawing on the server. Call check_request with this request_id (and wait_seconds) for the rest.'];
        } elseif (is_array($view['error'] ?? null)) {
            $data['error'] = self::explain(new HttpError((int) ($view['error']['status'] ?? 500), (string) ($view['error']['code'] ?? 'server_error'),
                (string) ($view['error']['message'] ?? ''), is_array($view['error']['details'] ?? null) ? $view['error']['details'] : []));
        }
        $result = ['content' => [self::json($data), ...$content]];
        if (!array_filter($options, static fn (array $option): bool => $option['state'] === 'done') && $open === []) {
            $result['isError'] = true;
        }
        return $result;
    }

    private function findCovers(array $args, \Closure $keepalive): array
    {
        $item = $this->book($args);
        $id = (string) $item['book']['id'];
        $run = $this->ai('ai/find-covers', ['id' => $id, 'metadata' => $item['metadata']], $keepalive);
        if (!$run['done']) {
            return $this->pending('job:' . $run['job'] . ':find:' . $id . ':0', 'Foliore\'s AI is still looking for covers.');
        }
        return $this->found($id, $run['data'], $keepalive);
    }

    /** The covers found that are cover images, downloaded and kept for a few hours, with their previews. */
    private function found(string $bookId, array $answer, \Closure $keepalive): array
    {
        $covers = [];
        $content = [];
        foreach (array_slice(is_array($answer['found'] ?? null) ? $answer['found'] : [], 0, self::MAX_FOUND) as $found) {
            $url = is_array($found) && is_string($found['imageUrl'] ?? null) ? $found['imageUrl'] : null;
            if ($url === null) {
                continue;
            }
            $keepalive('Downloading the covers found.');
            $candidate = $this->data($this->api('POST', 'ai/fetch-cover', ['id' => $bookId, 'imageUrl' => $url]))['candidate'] ?? null;
            if (!is_array($candidate)) {
                continue;
            }
            $cover = ['cover_id' => 'c' . $candidate['id'], 'source' => $found['label'] ?? null, 'page' => $found['pageUrl'] ?? null,
                'width' => $candidate['width'] ?? null, 'height' => $candidate['height'] ?? null];
            $covers[] = $cover;
            $preview = $this->candidatePreview($bookId, (string) $candidate['id']);
            if ($preview !== null) {
                $content[] = ['type' => 'text', 'text' => $cover['cover_id'] . ' (' . ($cover['source'] ?? '') . '):'];
                $content[] = $preview;
            }
        }
        $data = ['book_id' => $bookId, 'covers' => $covers] + ($covers === [] ? ['note' => 'No usable cover image was found.'] : []);
        return ['content' => [self::json($data), ...$content]];
    }

    private function checkRequest(array $args, \Closure $keepalive): array
    {
        $id = self::text($args, 'request_id', 200, true);
        $wait = self::integer($args, 'wait_seconds', 0, 0, 600);
        $deadline = min(time() + $wait, $this->deadline());
        if (preg_match('/^covers:([a-f0-9]{32}):([A-Za-z0-9_-]{1,32})$/D', (string) $id, $match) === 1) {
            $conversation = $this->data($this->api('POST', 'ai/conversations/get', ['id' => $match[1]]))['conversation'] ?? null;
            $bookId = is_array($conversation) ? (string) ($conversation['bookIds'][0] ?? '') : '';
            return $this->covers($bookId, $match[1], $match[2], $keepalive, $deadline);
        }
        if (preg_match('/^job:([a-f0-9]{32}):(fill|find):([A-Za-z0-9._-]{1,64}):([01])$/D', (string) $id, $match) === 1) {
            $run = $this->waitJob($match[1], $keepalive, $deadline);
            if (!$run['done']) {
                return $this->pending((string) $id, 'Still running on the server.');
            }
            return $match[2] === 'fill' ? $this->filled($match[3], $run['data'], $match[4] === '1') : $this->found($match[3], $run['data'], $keepalive);
        }
        throw new HttpError(422, 'invalid_field', 'request_id is not one this server gave.');
    }

    // --- Covers --------------------------------------------------------------

    private function listCovers(array $args): array
    {
        $item = $this->book($args);
        $id = (string) $item['book']['id'];
        $listed = $this->data($this->api('GET', 'covers', null, ['book' => $id]));
        $previews = ($args['include_previews'] ?? true) !== false;
        $covers = [];
        $content = [];
        foreach ($listed['covers'] ?? [] as $index => $cover) {
            $details = is_array($cover['details'] ?? null) ? $cover['details'] : [];
            $covers[] = ['cover_id' => 'h' . $cover['id'], 'source' => $cover['source'], 'current' => $cover['current'], 'theme' => $details['theme'] ?? null,
                'created' => gmdate('c', (int) floor(((int) $cover['createdAt']) / 1000)), 'width' => $cover['width'], 'height' => $cover['height']];
            if ($previews && $index < self::MAX_PREVIEWS) {
                $image = $this->api('GET', 'covers/image', null, ['id' => (string) $cover['id']]);
                $preview = $image->status === 200 ? self::image($image->output(), self::SMALL_WIDTH, self::SMALL_HEIGHT) : null;
                if ($preview !== null) {
                    $content[] = ['type' => 'text', 'text' => 'h' . $cover['id'] . ($cover['current'] ? ' (current)' : '') . ':'];
                    $content[] = $preview;
                }
            }
        }
        return ['content' => [self::json(['book_id' => $id, 'covers' => $covers]), ...$content]];
    }

    private function useCover(array $args): array
    {
        $item = $this->book($args);
        $id = (string) $item['book']['id'];
        $coverId = self::text($args, 'cover_id', 100, true);
        if (preg_match('/^(?:c([a-f0-9]{32}))?(?:h([a-f0-9]{32}))?$/D', (string) $coverId, $match) !== 1 || ($match[1] ?? '') . ($match[2] ?? '') === '') {
            throw new HttpError(422, 'invalid_field', 'cover_id must be one that generate_covers, find_covers or list_covers gave.');
        }
        $candidate = ($match[1] ?? '') !== '' ? $match[1] : null;
        $history = ($match[2] ?? '') !== '' ? $match[2] : null;
        // A kept cover first (a generated one becomes the series' look), and its history once it is gone.
        $this->data($this->api('POST', 'ai/use-cover', ['id' => $id, 'candidate' => $candidate ?? $history, 'history' => $history]));
        if ($candidate !== null) {
            // The book's covers conversation shows it as used, as when the person uses it there.
            $conversation = $this->data($this->api('POST', 'ai/conversations/find', ['kind' => 'covers', 'bookIds' => [$id]]))['conversation'] ?? null;
            if (is_array($conversation)) {
                $this->api('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'applied', 'candidate' => $candidate]);
            }
        }
        return $this->coverSet($id);
    }

    private function setCover(array $args): array
    {
        $item = $this->book($args);
        $id = (string) $item['book']['id'];
        $url = self::text($args, 'image_url', 2048);
        $data = $args['image_data'] ?? null;
        $file = $args['file'] ?? null;
        if (count(array_filter([$url, $data, $file], static fn (mixed $value): bool => $value !== null)) !== 1) {
            throw new HttpError(422, 'invalid_field', 'Give image_url, image_data or file.');
        }
        $bytes = match (true) {
            $url !== null => $this->downloaded($url),
            $file !== null => $this->downloaded(self::attachment($file, 'file')),
            default => self::decoded($data, 'image_data'),
        };
        if (str_starts_with($bytes, "PK\x03\x04")) {
            throw new HttpError(422, 'unreadable_image', 'This is a ZIP: set_cover takes one picture. add_covers adds the pictures of a ZIP to the book\'s covers.');
        }
        if (strlen($bytes) > Request::MAX_BINARY_BYTES || @getimagesizefromstring($bytes) === false) {
            throw new HttpError(422, 'unreadable_image', 'This is not a JPEG, PNG, WebP or GIF picture of up to 8 MB.');
        }
        $this->data($this->api('POST', 'books/cover', null, ['id' => $id], $bytes));
        return $this->coverSet($id);
    }

    /**
     * Pictures sent for a book, kept in its cover history as sent ones (as
     * one pasted in Edit › Covers) without using any: from addresses, base64
     * or files attached to the chat, a ZIP giving each picture in it. What
     * could not be added is said, and with nothing at all, the link where
     * the person pastes the picture in Foliore.
     */
    private function addCovers(array $args): array
    {
        $item = $this->book($args);
        $id = (string) $item['book']['id'];
        /** @var list<array{0: string, 1: \Closure(): string}> $sources what was sent: its name in the answer, and how to get its bytes */
        $sources = [];
        foreach (self::listOf($args, 'files') as $index => $file) {
            $name = is_array($file) && is_string($file['file_name'] ?? null) && trim($file['file_name']) !== '' ? mb_substr(trim($file['file_name']), 0, 200) : "files[$index]";
            $sources[] = [$name, fn (): string => $this->downloaded(self::attachment($file, "files[$index]"), self::MAX_ZIP_BYTES)];
        }
        foreach (self::listOf($args, 'image_urls') as $index => $url) {
            $sources[] = [is_string($url) ? mb_substr(trim($url), 0, 200) : "image_urls[$index]", function () use ($url, $index): string {
                if (!is_string($url) || trim($url) === '') {
                    throw new HttpError(422, 'invalid_field', "image_urls[$index] must be an address.");
                }
                return $this->downloaded(trim($url), self::MAX_ZIP_BYTES);
            }];
        }
        foreach (self::listOf($args, 'image_data') as $index => $data) {
            $sources[] = ["image_data[$index]", static fn (): string => self::decoded($data, "image_data[$index]")];
        }
        $link = $this->pasteLink($id);
        if ($sources === []) {
            return self::result(['added' => [], 'link' => $link,
                'note' => 'Nothing was sent. Give the person this link: it opens the book in Foliore with its covers\' panel, where they paste (Ctrl+V), drop or pick the picture, '
                    . 'which then joins the book\'s covers.']);
        }
        if (count($sources) > self::MAX_ADDED) {
            throw new HttpError(422, 'invalid_field', 'At most ' . self::MAX_ADDED . ' pictures in one call.');
        }
        $started = time();
        $added = [];
        $notAdded = [];
        $previews = [];
        $seen = [];
        $full = 'More than ' . self::MAX_ADDED . ' pictures in one call: send it again in another.';
        foreach ($sources as [$name, $fetch]) {
            if (count($added) >= self::MAX_ADDED) {
                $notAdded[] = ['from' => $name, 'reason' => $full];
                continue;
            }
            if (time() - $started > self::ADD_SECONDS) {
                $notAdded[] = ['from' => $name, 'reason' => 'Time ran out before it was downloaded: send it again in another call.'];
                continue;
            }
            try {
                $bytes = $fetch();
            } catch (HttpError $error) {
                $notAdded[] = ['from' => $name, 'reason' => self::explain($error)];
                continue;
            }
            $pictures = str_starts_with($bytes, "PK\x03\x04") ? $this->zipPictures($bytes, $name, self::MAX_ADDED - count($added)) : [['from' => $name, 'bytes' => $bytes]];
            unset($bytes);
            foreach ($pictures as $picture) {
                if (!isset($picture['bytes'])) {
                    $notAdded[] = $picture;
                    continue;
                }
                if (count($added) >= self::MAX_ADDED) {
                    $notAdded[] = ['from' => $picture['from'], 'reason' => $full];
                    continue;
                }
                $hash = sha1($picture['bytes']);
                if (isset($seen[$hash])) {
                    $notAdded[] = ['from' => $picture['from'], 'reason' => 'The same picture as ' . $seen[$hash] . '.'];
                    continue;
                }
                $seen[$hash] = $picture['from'];
                if (strlen($picture['bytes']) > Request::MAX_BINARY_BYTES || @getimagesizefromstring($picture['bytes']) === false) {
                    $notAdded[] = ['from' => $picture['from'], 'reason' => 'This is not a JPEG, PNG, WebP or GIF picture of up to 8 MB.'];
                    continue;
                }
                try {
                    $cover = $this->data($this->api('POST', 'covers/add', null, ['book' => $id], $picture['bytes']))['cover'];
                } catch (HttpError $error) {
                    $notAdded[] = ['from' => $picture['from'], 'reason' => self::explain($error)];
                    continue;
                }
                $added[] = ['cover_id' => 'h' . $cover['id'], 'from' => $picture['from'], 'width' => $cover['width'], 'height' => $cover['height']];
                $preview = count($previews) < 2 * self::MAX_ADDED_PREVIEWS ? self::image($picture['bytes'], self::SMALL_WIDTH, self::SMALL_HEIGHT) : null;
                if ($preview !== null) {
                    $previews[] = ['type' => 'text', 'text' => 'h' . $cover['id'] . ':'];
                    $previews[] = $preview;
                }
            }
        }
        if ($added === []) {
            return self::failed('No picture was added. ' . implode(' ', array_map(static fn (array $one): string => $one['from'] . ': ' . $one['reason'], $notAdded))
                . ' If the person has the picture, they can paste it in Foliore here: ' . $link);
        }
        $answer = ['book_id' => $id, 'added' => $added, 'note' => 'The book keeps its cover. use_cover with a cover_id makes one its cover; the person also finds them among the book\'s covers in Foliore.'];
        if ($notAdded !== []) {
            $answer['not_added'] = $notAdded;
        }
        return ['content' => [self::json($answer), ...$previews]];
    }

    /**
     * The pictures of a ZIP, in the order of their names (cover-2 before
     * cover-10), each named "file.zip › entry"; other files are left out.
     * Only the first $room are read; the rest are listed as not added.
     *
     * @return list<array{from: string, bytes?: string, reason?: string}>
     */
    private function zipPictures(string $bytes, string $name, int $room): array
    {
        $temp = new TempFiles($this->app->libraryDir());
        try {
            $path = $temp->create('.zip');
            $zip = new \ZipArchive();
            if (file_put_contents($path, $bytes) !== strlen($bytes) || $zip->open($path, \ZipArchive::RDONLY) !== true) {
                return [['from' => $name, 'reason' => 'This ZIP could not be opened.']];
            }
            try {
                $entries = [];
                for ($index = 0; $index < min($zip->numFiles, self::MAX_ZIP_ENTRIES); $index++) {
                    $stat = $zip->statIndex($index);
                    $entry = is_array($stat) ? (string) $stat['name'] : '';
                    if (preg_match('/\.(jpe?g|png|webp|gif)$/i', $entry) === 1 && preg_match('#(^|/)(__MACOSX/|\.)#', $entry) !== 1) {
                        $entries[$index] = $entry;
                    }
                }
                natcasesort($entries);
                $pictures = [];
                foreach ($entries as $index => $entry) {
                    $from = $name . ' › ' . mb_substr($entry, 0, 200);
                    $stat = $zip->statIndex($index);
                    if ($room <= 0) {
                        $pictures[] = ['from' => $from, 'reason' => 'More than ' . self::MAX_ADDED . ' pictures in one call: send it again in another.'];
                        continue;
                    }
                    if (!is_array($stat) || (int) $stat['size'] > Request::MAX_BINARY_BYTES) {
                        $pictures[] = ['from' => $from, 'reason' => 'This is not a JPEG, PNG, WebP or GIF picture of up to 8 MB.'];
                        continue;
                    }
                    $picture = $zip->getFromIndex($index, Request::MAX_BINARY_BYTES + 1);
                    $pictures[] = is_string($picture) && $picture !== '' ? ['from' => $from, 'bytes' => $picture] : ['from' => $from, 'reason' => 'It could not be read from the ZIP.'];
                    $room--;
                }
                return $pictures === [] ? [['from' => $name, 'reason' => 'This ZIP has no JPEG, PNG, WebP or GIF pictures.']] : $pictures;
            } finally {
                $zip->close();
            }
        } finally {
            $temp->cleanUp();
        }
    }

    /** The address of the book in Foliore with its covers' panel open, where the person pastes, drops or picks a picture. */
    private function pasteLink(string $bookId): string
    {
        return ($this->origin->isHttps() ? 'https' : 'http') . '://' . $this->origin->host() . $this->origin->basePath() . '#/book/' . rawurlencode($bookId) . '/cover';
    }

    /** A file downloaded from a public https address (a picture, or for add_covers a ZIP of them). */
    private function downloaded(string $url, int $maxBytes = CoverDownload::MAX_BYTES, string $accept = self::ANY_FILE, int $timeout = 30): string
    {
        if (!CoverDownload::allowedAddress($url)) {
            throw new HttpError(422, 'unreadable_image', self::unreachable($url));
        }
        $bytes = (new CoverDownload($this->app->aiImageFetch, $maxBytes, $accept, $timeout))->get($url);
        if ($bytes === null) {
            throw new HttpError(422, 'unreadable_image', 'Nothing could be downloaded from this address. Only public https addresses work, up to '
                . intdiv($maxBytes, 1024 * 1024) . ' MB.');
        }
        return $bytes;
    }

    /** Why an address can't be downloaded, in words an assistant can act on. */
    private static function unreachable(string $url): string
    {
        if (preg_match('#^(/|sandbox:|file:|attachment:)#i', $url) === 1 || str_contains($url, '/mnt/')) {
            return 'This is a path in your own sandbox, which Foliore can\'t reach. Ask the person to attach the file to the chat (it then comes as a file).';
        }
        return 'Only public https addresses work.';
    }

    /** The download link of a file attached to the chat (ChatGPT's file params). */
    private static function attachment(mixed $file, string $name): string
    {
        $url = is_array($file) ? ($file['download_url'] ?? null) : null;
        if (!is_string($url) || trim($url) === '') {
            throw new HttpError(422, 'invalid_field', "$name must be a file attached to the chat, with its download_url.");
        }
        return trim($url);
    }

    /** Bytes given as base64 or as a data URL. */
    private static function decoded(mixed $data, string $name): string
    {
        if (!is_string($data)) {
            throw new HttpError(422, 'invalid_field', "$name must be base64 or a data URL.");
        }
        $data = (string) preg_replace('/^data:[a-z0-9+.\/-]+;base64,/i', '', trim($data));
        $bytes = base64_decode((string) preg_replace('/\s+/', '', $data), true);
        if ($bytes === false || $bytes === '') {
            throw new HttpError(422, 'invalid_field', "$name is not base64.");
        }
        return $bytes;
    }

    /** A list given (or one value of it given alone). */
    private static function listOf(array $args, string $name): array
    {
        $value = $args[$name] ?? null;
        if ($value === null) {
            return [];
        }
        if (is_string($value) || (is_array($value) && !array_is_list($value))) {
            return [$value];
        }
        if (!is_array($value)) {
            throw new HttpError(422, 'invalid_field', "$name must be a list.");
        }
        return $value;
    }

    /**
     * The book's new file, from an address or base64, sent up as the page
     * sends one (uploads/start with replace, its parts, uploads/finish).
     */
    private function replaceFile(array $args): array
    {
        $item = $this->book($args);
        $id = (string) $item['book']['id'];
        $url = self::text($args, 'file_url', 2048);
        $data = $args['file_data'] ?? null;
        $file = $args['file'] ?? null;
        if (count(array_filter([$url, $data, $file], static fn (mixed $value): bool => $value !== null)) !== 1) {
            throw new HttpError(422, 'invalid_field', 'Give file_url, file_data or file.');
        }
        if ($url !== null || $file !== null) {
            $address = $url ?? self::attachment($file, 'file');
            if (!CoverDownload::allowedAddress($address)) {
                throw new HttpError(422, 'cannot_open', self::unreachable($address));
            }
            $bytes = (new CoverDownload($this->app->aiImageFetch, self::MAX_REPLACEMENT_BYTES, 'application/epub+zip,application/zip;q=0.9,*/*;q=0.5', 120))->get($address);
            if ($bytes === null) {
                throw new HttpError(422, 'cannot_open', 'No file could be downloaded from this address. Only public https addresses work, up to '
                    . intdiv(self::MAX_REPLACEMENT_BYTES, 1024 * 1024) . ' MB.');
            }
            $attached = is_array($file) && is_string($file['file_name'] ?? null) ? trim($file['file_name']) : null;
            $name = $attached ?? rawurldecode(basename((string) parse_url($address, PHP_URL_PATH)));
        } else {
            $bytes = self::decoded($data, 'file_data');
            $name = '';
        }
        if (strlen($bytes) > self::MAX_REPLACEMENT_BYTES || !str_starts_with($bytes, "PK")) {
            throw new HttpError(422, 'cannot_open', 'This is not an EPUB file of up to ' . intdiv(self::MAX_REPLACEMENT_BYTES, 1024 * 1024) . ' MB.');
        }
        if (preg_match('/\.epub$/i', $name) !== 1 || mb_strlen($name) > 200) {
            $name = PreparedEpub::exportFileName((string) $item['metadata']['title'], $item['metadata']['authors']);
        }
        $upload = $this->data($this->api('POST', 'uploads/start', ['name' => $name, 'size' => strlen($bytes), 'replace' => $id]));
        $part = max(1, (int) ($upload['partBytes'] ?? 0));
        for ($offset = 0; $offset < strlen($bytes); $offset += $part) {
            $this->data($this->api('POST', 'uploads/part', null, ['id' => $upload['id'], 'offset' => $offset], substr($bytes, $offset, $part)));
        }
        $result = $this->data($this->api('POST', 'uploads/finish', ['id' => $upload['id']]))['result'] ?? [];
        if (($result['status'] ?? null) !== 'replaced') {
            $reason = (string) ($result['reason'] ?? 'failed');
            return self::failed(match ($reason) {
                'same_file' => 'This file is already the book\'s file.',
                'other_book' => 'This file is already another book of the library: "' . ($result['title'] ?? '') . '".',
                'too_large' => 'The file is larger than the library takes.',
                default => 'This file could not be opened as an EPUB that the reader can read.',
            });
        }
        $book = $this->reload($id);
        return self::result(['replaced' => true, 'book' => $this->brief($book) + ['file_size_bytes' => (int) $book['book']['fileSizeBytes']]]);
    }

    /** The book after its cover changed, with the new cover. */
    private function coverSet(string $id): array
    {
        $item = $this->reload($id);
        $cover = $this->bookCover($item);
        return ['content' => [self::json(['cover_set' => true, 'book' => $this->brief($item)]), ...($cover === null ? [] : [$cover])]];
    }

    // --- The app's own API, as this account ------------------------------------

    /** One of the app's API routes, as this account's access: the checks and the answer the page would get. */
    private function api(string $method, string $route, ?array $json = null, array $query = [], ?string $raw = null): Response
    {
        return $this->app->handle($this->internal($method, $route, $json, $query, $raw));
    }

    private function internal(string $method, string $route, ?array $json = null, array $query = [], ?string $raw = null): Request
    {
        $server = array_intersect_key($this->origin->server, array_flip(self::SERVER)) + ['REQUEST_METHOD' => $method, 'HTTP_USER_AGENT' => 'Foliore MCP'];
        if ($method === 'POST') {
            $server += ['CONTENT_TYPE' => $raw !== null ? 'application/octet-stream' : 'application/json', 'HTTP_X_FOLIORE_REQUEST' => '1',
                'HTTP_X_FOLIORE_CSRF' => $this->session['csrf']];
        }
        $body = $raw ?? ($json === null ? '' : json_encode($json, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return new Request($method, ['api' => $route] + $query, $server, [Sessions::COOKIE => $this->session['token']], $body, internal: true);
    }

    /** What a route answered, or its error as an HttpError. */
    private function data(Response $response): array
    {
        $data = json_decode(trim($response->output()), true);
        if ($response->status >= 400) {
            $error = is_array($data['error'] ?? null) ? $data['error'] : [];
            throw new HttpError($response->status, (string) ($error['code'] ?? 'server_error'), (string) ($error['message'] ?? ''),
                array_diff_key($error, ['code' => true, 'message' => true]));
        }
        return is_array($data) ? $data : [];
    }

    /**
     * An AI route: in a separate process where the server has one, waited
     * for until this call must answer; otherwise here, while it waits.
     *
     * @return array{done: true, data: array}|array{done: false, job: string}
     */
    private function ai(string $route, array $body, \Closure $keepalive): array
    {
        $job = (new Jobs($this->app))->spawn($this->internal('POST', $route, $body), $route, $body);
        if ($job === null) {
            return ['done' => true, 'data' => $this->beating($keepalive, fn (): array => $this->data($this->api('POST', $route, $body)))];
        }
        return $this->waitJob($job, $keepalive, $this->deadline());
    }

    /** @return array{done: true, data: array}|array{done: false, job: string} */
    private function waitJob(string $job, \Closure $keepalive, int $deadline): array
    {
        while (true) {
            $response = $this->api('POST', 'jobs/result', ['id' => $job]);
            if ($response->status !== 202) {
                return ['done' => true, 'data' => $this->data($response)];
            }
            if (time() >= $deadline) {
                return ['done' => false, 'job' => $job];
            }
            $keepalive();
            usleep(1_500_000);
        }
    }

    /** Runs $work here with the call's keepalive beating while it waits for the AI. */
    private function beating(\Closure $keepalive, \Closure $work): mixed
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        $outer = Heartbeat::current();
        Heartbeat::set(static function () use ($outer, $keepalive): void {
            if ($outer !== null) {
                $outer();
            }
            $keepalive();
        });
        try {
            return $work();
        } finally {
            Heartbeat::set($outer);
        }
    }

    /** When a call that waits must answer: before the web server stops it (Hostinger: 120 s), else in 14 minutes. */
    private function deadline(): int
    {
        return time() + ($this->app->mcpWait ?? max(20, min(840, (Spawn::webLimit() ?? 900) - 25)));
    }

    private function pending(string $requestId, string $note): array
    {
        return self::result(['status' => 'working', 'request_id' => $requestId, 'note' => $note . ' Call check_request with this request_id (and wait_seconds) for the result.']);
    }

    // --- Books ---------------------------------------------------------------

    /** The book named by book_id, in the library (not the Trash). */
    private function book(array $args): array
    {
        $id = $args['book_id'] ?? null;
        $item = is_string($id) && preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $id) === 1 ? (new Books($this->app->pdo()))->get($id) : null;
        if ($item === null || $item['book']['trashedAt'] !== null) {
            throw new HttpError(404, 'book_not_found');
        }
        return $item;
    }

    private function reload(string $id): array
    {
        return (new Books($this->app->pdo()))->get($id) ?? throw new HttpError(404, 'book_not_found');
    }

    /** @return list<string> */
    private function bookIds(array $args, string $name, int $max, array $exclude): array
    {
        $ids = $args[$name] ?? [];
        if (!is_array($ids) || count($ids) > $max) {
            throw new HttpError(422, 'invalid_field', "$name must list up to $max books.");
        }
        $list = [];
        foreach ($ids as $id) {
            $id = (string) $this->book(['book_id' => $id])['book']['id'];
            if (!in_array($id, $exclude, true) && !in_array($id, $list, true)) {
                $list[] = $id;
            }
        }
        return $list;
    }

    /** What list_books says of a book. */
    private function brief(array $item): array
    {
        $m = $item['metadata'];
        return [
            'id' => $item['book']['id'],
            'title' => $m['title'],
            'authors' => $m['authors'],
            'series_name' => $m['seriesName'],
            'series_index' => $m['seriesIndex'],
            'language' => $m['language'],
            'tags' => $m['tags'],
            'missing' => array_values(array_filter(self::MISSING, static fn (string $field): bool => self::lacks($item, $field))),
            'reading' => Reading::status($this->activityOf($item)),
        ];
    }

    /**
     * The reading activity of the books listed, by id (see Reading::activity).
     *
     * @param list<array<string, mixed>> $items
     * @return array<string, array<string, mixed>>
     */
    private function readingOf(array $items): array
    {
        $hashes = [];
        foreach ($items as $item) {
            $hashes[(string) $item['book']['id']] = (string) $item['book']['originalHashSha256'];
        }
        return $this->reading()->activity($hashes);
    }

    /** @return array<string, mixed>|null */
    private function activityOf(array $item): ?array
    {
        $id = (string) $item['book']['id'];
        if ($this->activity !== null && array_key_exists($id, $this->activity)) {
            return $this->activity[$id];
        }
        return $this->reading()->activityOf($id, (string) $item['book']['originalHashSha256']);
    }

    private function reading(): Reading
    {
        return new Reading($this->app->pdo(), (string) $this->app->settings()->get('device_id', 'web'), fn (): int => $this->app->nowMillis());
    }

    /** Where the person is with the book: status, how far (percent) and when, as dates. */
    private function readingDetails(array $item): array
    {
        $activity = $this->activityOf($item);
        $status = Reading::status($activity);
        $day = static fn (?int $ms): ?string => $ms !== null && $ms > 0 ? gmdate('Y-m-d', intdiv($ms, 1000)) : null;
        $fraction = $activity['fraction'] ?? null;
        return [
            'status' => $status,
            'percent' => in_array($status, ['reading', 'abandoned'], true) && is_float($fraction) && $fraction > 0 ? (int) floor($fraction * 100) : null,
            'last_read_on' => $day($activity['lastReadAt'] ?? null),
            'read_on' => $status === 'read' ? $day($activity['readOn'] ?? null) : null,
        ];
    }

    /** Every detail of a book. */
    private function describe(array $item): array
    {
        $book = $item['book'];
        return ['id' => $book['id']] + self::snake(array_intersect_key($item['metadata'], array_flip(self::FIELDS))) + [
            'identifiers' => (object) $item['metadata']['identifiers'],
            'has_cover' => $book['coverImagePath'] !== null,
            'file_size_bytes' => $book['fileSizeBytes'],
            'imported_at' => $book['importedAt'],
            'updated_at' => $book['updatedAt'],
            // The person's 1 to 5 stars, or null.
            'rating' => $book['rating'] ?? null,
            'reading' => $this->readingDetails($item),
        ];
    }

    private static function lacks(array $item, string $field): bool
    {
        $m = $item['metadata'];
        return match ($field) {
            'authors' => $m['authors'] === [],
            'description' => trim((string) $m['description']) === '',
            'cover' => $item['book']['coverImagePath'] === null,
            'tags' => $m['tags'] === [],
            'series' => trim((string) $m['seriesName']) === '',
            'language' => trim((string) $m['language']) === '',
            'publisher' => trim((string) $m['publisher']) === '',
            'published_date' => trim((string) $m['publishedDate']) === '',
            'isbn' => trim((string) $m['isbn']) === '',
            'sort_author' => trim((string) $m['sortAuthor']) === '',
            default => false,
        };
    }

    /** A passage from the middle of the book, as Foliore's AI reads it for the About text. */
    private function sample(array $item): ?string
    {
        $blob = $item['book']['originalFilePath'] ?? null;
        if (!is_string($blob)) {
            return null;
        }
        $key = Guard::libraryKey($this->app, $this->session);
        $temp = new TempFiles($this->app->libraryDir());
        try {
            $path = $temp->create('.epub');
            (new BlobStore($this->app->pdo(), $this->app->libraryDir()))->readToFile($blob, $key, $path);
            $archive = EpubArchive::open($path);
            try {
                return TextSample::middle($archive);
            } finally {
                $archive->close();
            }
        } catch (\Throwable $error) {
            error_log('[Foliore] MCP: no text sample: ' . $error->getMessage());
            return null;
        } finally {
            $temp->cleanUp();
        }
    }

    // --- Pictures --------------------------------------------------------------

    private function bookCover(array $item): ?array
    {
        $response = $this->api('GET', 'books/cover', null, ['id' => (string) $item['book']['id'], 'size' => 'full']);
        return $response->status === 200 ? self::image($response->output(), self::PREVIEW_WIDTH, self::PREVIEW_HEIGHT) : null;
    }

    private function candidatePreview(string $bookId, string $candidate): ?array
    {
        $response = $this->api('GET', 'ai/candidate', null, ['book' => $bookId, 'id' => $candidate]);
        return $response->status === 200 ? self::image($response->output(), self::PREVIEW_WIDTH, self::PREVIEW_HEIGHT) : null;
    }

    /** A picture the assistant can look at, as a JPEG within the size. */
    private static function image(string $bytes, int $width, int $height): ?array
    {
        $jpeg = CoverImage::fitted($bytes, $width, $height);
        return $jpeg === null ? null : ['type' => 'image', 'data' => base64_encode($jpeg), 'mimeType' => 'image/jpeg'];
    }

    // --- Values ----------------------------------------------------------------

    /** The account's language, for what the AI writes for the person in the app (its notes, the conversations). */
    private function language(): string
    {
        return Languages::code((string) $this->app->settings()->get('language', 'en')) ?? 'en';
    }

    /** A field's value from the arguments, as the app keeps it. */
    private static function field(string $name, mixed $value): mixed
    {
        if (in_array($name, ['authors', 'tags'], true)) {
            if ($value === null) {
                return [];
            }
            if (!is_array($value) || !array_is_list($value) || array_filter($value, static fn (mixed $item): bool => !is_string($item)) !== []) {
                throw new HttpError(422, 'invalid_field', "$name must be a list of texts.");
            }
            return array_values(array_filter(array_map('trim', $value), static fn (string $item): bool => $item !== ''));
        }
        if ($name === 'series_index') {
            if ($value !== null && (!is_int($value) && !is_float($value) || $value < 0 || $value > 9999)) {
                throw new HttpError(422, 'invalid_field', 'series_index must be a number from 0 to 9999, or null.');
            }
            return $value === null ? null : (float) $value;
        }
        if ($value !== null && !is_string($value)) {
            throw new HttpError(422, 'invalid_field', "$name must be text or null.");
        }
        $value = $value === null ? null : trim($value);
        if ($value === '' || $value === null) {
            if ($name === 'title') {
                throw new HttpError(422, 'title_required', 'A book needs a title.');
            }
            return null;
        }
        return match ($name) {
            'language' => Languages::code($value) ?? $value,
            'description' => AboutHtml::clean($value),
            'isbn' => (string) preg_replace('/[^0-9Xx]/', '', $value) ?: $value,
            default => $value,
        };
    }

    /** The app's field names as this server's. */
    private static function snake(array $metadata): array
    {
        $out = [];
        foreach (self::FIELDS as $name => $field) {
            if (array_key_exists($field, $metadata)) {
                $out[$name] = $metadata[$field];
            }
        }
        return $out;
    }

    private static function text(array $args, string $name, int $max, bool $required = false): ?string
    {
        $value = $args[$name] ?? null;
        if ($value === null && !$required) {
            return null;
        }
        if (!is_string($value) || ($required && trim($value) === '')) {
            throw new HttpError(422, 'invalid_field', "$name must be a non-empty text.");
        }
        $value = trim($value);
        if (mb_strlen($value) > $max) {
            throw new HttpError(422, 'invalid_field', "$name is longer than $max characters.");
        }
        return $value === '' ? null : $value;
    }

    private static function integer(array $args, string $name, int $default, int $min, int $max): int
    {
        $value = $args[$name] ?? $default;
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new HttpError(422, 'invalid_field', "$name must be a whole number from $min" . ($max === PHP_INT_MAX ? ' up' : " to $max") . '.');
        }
        return $value;
    }

    // --- Answers -----------------------------------------------------------------

    private static function json(array $data): array
    {
        return ['type' => 'text', 'text' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE)];
    }

    private static function result(array $data): array
    {
        return ['content' => [self::json($data)]];
    }

    private static function failed(string $message): array
    {
        return ['content' => [['type' => 'text', 'text' => $message]], 'isError' => true];
    }

    /** What went wrong, in words an assistant can act on. */
    private static function explain(HttpError $error): string
    {
        $detail = is_string($error->details['detail'] ?? null) ? ' (' . $error->details['detail'] . ')' : '';
        return match ($error->errorCode) {
            'book_not_found' => 'There is no book with this id in the library (list_books gives the ids).',
            'ai_not_configured' => 'This account has no AI key yet: the person adds one in Foliore, Settings › AI.',
            'ai_openai_needed' => 'Covers are drawn by OpenAI or Gemini, and this account has neither key: the person adds one in Foliore, Settings › AI.',
            'ai_key_rejected', 'ai_anthropic_key_rejected', 'ai_gemini_key_rejected' => 'The AI provider refused the account\'s key' . $detail . '. The person can check it in Foliore, Settings › AI.',
            'ai_quota', 'ai_anthropic_quota', 'ai_gemini_quota' => 'The account\'s AI key has no credits left' . $detail . '.',
            'ai_rate_limited' => 'The AI provider asks to slow down. Try again in a minute.',
            'ai_request_failed' => 'The AI request failed: ' . $error->getMessage(),
            'ai_busy' => 'Foliore\'s AI is still working on this book\'s covers. Try again when it ends.',
            'ai_cover_expired' => 'This cover is no longer kept. Use one from list_covers, or make new ones.',
            'not_signed_in' => 'This access no longer opens the library (it was started over). Make a new token in Foliore, Settings.',
            'job_not_found', 'request_not_found' => 'This request is no longer on the server. Covers drawn are in list_covers.',
            'unreadable_image' => $error->getMessage() === 'unreadable_image' ? 'This picture could not be read.' : $error->getMessage(),
            'title_required' => 'A book needs a title.',
            default => $error->getMessage(),
        };
    }
}

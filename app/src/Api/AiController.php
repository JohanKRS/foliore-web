<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\Ai\AboutHtml;
use Foliore\Ai\AiFailure;
use Foliore\Ai\AiModels;
use Foliore\Ai\AiService;
use Foliore\Ai\AiSettings;
use Foliore\Ai\BookChat;
use Foliore\Ai\Candidates;
use Foliore\Ai\Claude;
use Foliore\Ai\ClaudeModels;
use Foliore\Ai\Conversations;
use Foliore\Ai\CoverBriefs;
use Foliore\Ai\CoverDesign;
use Foliore\Ai\CoverDownload;
use Foliore\Ai\CoverPresets;
use Foliore\Ai\CoverPrompts;
use Foliore\Ai\Gemini;
use Foliore\Ai\GeminiModels;
use Foliore\Ai\ImageSizes;
use Foliore\Ai\LibraryCatalog;
use Foliore\Ai\MetadataStandard;
use Foliore\Ai\OpenAi;
use Foliore\Ai\VoiceSamples;
use Foliore\Ai\Work\CoversWork;
use Foliore\Ai\Work\EditWork;
use Foliore\Ai\Work\SeriesWork;
use Foliore\App;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Library\Books;
use Foliore\Library\CoverHistory;
use Foliore\Library\Importer;
use Foliore\Metadata\Fields;
use Foliore\Metadata\Languages;
use Foliore\Security\LibraryKey;
use Foliore\Storage\BlobStore;
use Foliore\Epub\CoverImage;
use Foliore\Epub\EpubArchive;
use Foliore\Epub\EpubParser;
use Foliore\Epub\TextSample;
use Foliore\Storage\TempFiles;

/**
 * The optional AI features, with the person's own OpenAI API key, as in the
 * app: a preview of a book's details, covers found on the web and new covers
 * drawn in two styles. Each request makes at most one call to OpenAI (they
 * can take a minute); found covers are then downloaded one per request.
 * Nothing changes in the book until the person applies a preview (and saves
 * it) or uses a cover.
 */
final class AiController
{
    /**
     * Books filled in by one request: a request that also checks the web
     * takes longer with every book, and must end before the time limit.
     * More books go in several requests, each carrying the style of the
     * ones before it.
     */
    public const BATCH_BOOKS = 4;
    /** Books already filled in that a request gets as examples of the batch's style. */
    public const BATCH_EXAMPLES = 6;
    /** Titles of the set a series cover is drawn for. */
    public const MAX_SET = 40;
    /** Books of the library listed to choose from as a style, and chosen at most. */
    public const MAX_RELATED = 30;
    public const MAX_STYLE_REFERENCES = 6;
    /** Messages, answers and rounds of covers a conversation beside the covers holds, and covers it shows as previews. */
    public const MAX_CHAT_ENTRIES = 80;
    public const MAX_CHAT_PREVIEWS = 12;
    /** Whose the images pasted as references are in the AI's temporary folder: the account's, sealed with its key, for no book in particular. */
    private const PASTED = 'pasted';
    /** The key's models are listed again after a day, for a new model to become the newest. */
    private const MODEL_LIST_AGE = 24 * 3600 * 1000;
    /** The last AI made for a request, whose Google search suggestions go with the answer. */
    private ?AiService $lastService = null;

    public function __construct(private readonly App $app)
    {
    }

    public function status(Request $request): Response
    {
        Guard::session($this->app, $request);
        return Response::json(['ai' => $this->settings()->status()]);
    }

    /** An API key of OpenAI (the default), of Anthropic ("provider": "anthropic") or of Google ("provider": "gemini"). */
    public function saveKey(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $key = Guard::libraryKey($this->app, $session);
        $data = $request->json();
        if (!$this->settings()->saveApiKey(Guard::string($data, 'apiKey', 1024), $key->publicKey, self::provider($data))) {
            throw new HttpError(400, 'invalid_api_key');
        }
        return $this->saved();
    }

    public function clearKey(Request $request): Response
    {
        Guard::session($this->app, $request);
        $this->settings()->clearApiKey(self::provider($request->json()));
        return $this->saved();
    }

    /** The provider a key route is about: "openai" when none is given, as before the other keys could be added. */
    private static function provider(array $data): string
    {
        $provider = Guard::string($data, 'provider', 16);
        if ($provider !== '' && !in_array($provider, AiSettings::PROVIDERS, true)) {
            throw new HttpError(400, 'invalid_field', 'provider must be openai, anthropic or gemini.', ['field' => 'provider']);
        }
        return $provider === '' ? 'openai' : $provider;
    }

    /** Which language tags and the About text are written in: each book's own, or Foliore's. */
    public function saveTextLanguage(Request $request): Response
    {
        Guard::session($this->app, $request);
        if (!$this->settings()->saveTextLanguage(Guard::string($request->json(), 'value', 16))) {
            throw new HttpError(400, 'invalid_field', 'value must be book or app.', ['field' => 'value']);
        }
        return $this->saved();
    }

    /**
     * The models the API keys list, for Settings to choose from, and the
     * newest of each kind, which "Newest" means today: OpenAI's text, image
     * and voice models, Claude's, and Gemini's text and image models. A key
     * whose list can't be had is in "failed", while the others' lists still
     * come.
     */
    public function models(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $key = Guard::libraryKey($this->app, $session);
        $settings = $this->settings();
        $openAi = $settings->apiKey($key, 'openai');
        $anthropic = $settings->apiKey($key, 'anthropic');
        $google = $settings->apiKey($key, 'gemini');
        if ($openAi === null && $anthropic === null && $google === null) {
            throw new HttpError(409, 'ai_not_configured');
        }
        $this->requireCurl();
        $choices = ['text' => [], 'image' => [], 'voice' => [], 'transcribe' => []];
        $claude = [];
        $gemini = ['text' => [], 'image' => [], 'voice' => []];
        $failed = [];
        $failure = null;
        if ($openAi !== null) {
            try {
                $choices = $this->modelList($openAi, true);
            } catch (AiFailure $error) {
                error_log('[Foliore] OpenAI models could not be listed: ' . $error->reason);
                [$failed[], $failure] = ['openai', $error];
                $choices = $settings->modelList(PHP_INT_MAX, 0) ?? $choices;
            }
        }
        if ($anthropic !== null) {
            try {
                $claude = $this->claudeModels($anthropic, true);
            } catch (AiFailure $error) {
                error_log('[Foliore] Claude models could not be listed: ' . $error->reason);
                [$failed[], $failure] = ['anthropic', $error];
                $claude = $settings->claudeModelList(PHP_INT_MAX, 0) ?? [];
            }
        }
        if ($google !== null) {
            try {
                $gemini = $this->geminiModels($google, true);
            } catch (AiFailure $error) {
                error_log('[Foliore] Gemini models could not be listed: ' . $error->reason);
                [$failed[], $failure] = ['gemini', $error];
                $gemini = $settings->geminiModelList(PHP_INT_MAX, 0) ?? $gemini;
            }
        }
        if ($failure !== null && count($failed) === ($openAi !== null ? 1 : 0) + ($anthropic !== null ? 1 : 0) + ($google !== null ? 1 : 0)) {
            // No list came at all: the page says why, as before.
            $this->call(static fn () => throw $failure);
        }
        return Response::json(['models' => $choices + [
            'claude' => $claude,
            'gemini' => $gemini,
            'failed' => $failed,
            'newest' => ['text' => AiModels::newest($choices['text']), 'image' => AiModels::newest($choices['image']), 'voice' => $choices['voice'][0]['id'] ?? null,
                'claude' => ClaudeModels::newest($claude), 'gemini' => GeminiModels::newest($gemini['text']), 'geminiImage' => GeminiModels::newestImage($gemini['image']),
                'geminiVoice' => GeminiModels::newestVoice($gemini['voice'] ?? [])],
        ], 'ai' => $settings->status()]);
    }

    /**
     * A voice's sample for Settings › AI, spoken by the voice conversation's
     * own model, so it sounds as it will in the reader: a short conversation
     * that only listens, started here with the key like ai/voice-call, in
     * which the model says one sentence in the language chosen.
     */
    public function voiceSample(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $voice = $data['voice'] ?? null;
        if (!is_string($voice) || !in_array($voice, ($data['provider'] ?? null) === 'gemini' ? AiSettings::GEMINI_VOICES : AiSettings::VOICES, true)) {
            throw new HttpError(400, 'invalid_field', 'Unknown voice.', ['field' => 'voice']);
        }
        $language = VoiceSamples::language(is_string($data['language'] ?? null) ? $data['language'] : '');
        if (($data['provider'] ?? null) === 'gemini') {
            return Response::json($this->liveSample($voice, $language, Guard::libraryKey($this->app, $session)));
        }
        $offer = self::offer($data);
        $apiKey = $this->apiKey(Guard::libraryKey($this->app, $session));
        [$model] = $this->voiceModel($apiKey);
        $config = [
            'type' => 'realtime',
            'model' => $model,
            'instructions' => VoiceSamples::instructions($voice, $language),
            'audio' => ['input' => ['turn_detection' => null], 'output' => ['voice' => $voice]],
        ];
        $answer = $this->call(fn (): string => (new OpenAi($apiKey, $this->app->openAiPost))->realtimeCall($offer, $config));
        return Response::json(['sdp' => $answer]);
    }

    /**
     * A Gemini voice's sample: a token for a short conversation in which the
     * voice model says the sample's sentence when the page asks it to.
     *
     * @return array{provider: string, token: string, socket: string, model: string}
     */
    private function liveSample(string $voice, string $language, LibraryKey $key): array
    {
        [$apiKey, $model] = $this->liveModel($key);
        $locale = VoiceSamples::liveLocale($language);
        $setup = [
            'model' => 'models/' . $model,
            'generationConfig' => ['responseModalities' => ['AUDIO'], 'speechConfig' => ['voiceConfig' => ['prebuiltVoiceConfig' => ['voiceName' => $voice]]]
                + ($locale === null ? [] : ['languageCode' => $locale])],
            'systemInstruction' => ['parts' => [['text' => VoiceSamples::instructions($voice, $language)]]],
        ];
        $token = $this->call(fn (): string => (new Gemini($apiKey, $this->app->openAiPost))->liveToken($setup));
        return ['provider' => 'gemini', 'token' => $token, 'socket' => Gemini::LIVE_SOCKET, 'model' => $model];
    }

    /**
     * Google's key and the voice model of Gemini's voice conversation: the
     * one chosen, or the newest the key lists.
     *
     * @return array{0: string, 1: string}
     */
    private function liveModel(LibraryKey $key): array
    {
        $settings = $this->settings();
        $apiKey = $settings->apiKey($key, 'gemini');
        if ($apiKey === null) {
            throw new HttpError(409, 'ai_not_configured');
        }
        $this->requireCurl();
        $chosen = $settings->models()['geminiVoiceModel'];
        $model = $chosen ?? GeminiModels::newestVoice($this->geminiModels($apiKey, false)['voice'] ?? []) ?? Gemini::FALLBACK_VOICE;
        return [$apiKey, $model];
    }

    /** The browser's WebRTC offer, which goes to OpenAI as it is. */
    private static function offer(array $data): string
    {
        $offer = $data['sdp'] ?? null;
        if (!is_string($offer) || strlen($offer) > 32768 || !str_starts_with($offer, 'v=0')) {
            throw new HttpError(400, 'invalid_field', 'sdp must be the offer.', ['field' => 'sdp']);
        }
        return $offer;
    }

    /**
     * The voice conversation's model: the one chosen, or the newest the key
     * lists; and the key's list when it was read.
     *
     * @return array{0: string, 1: ?array}
     */
    private function voiceModel(string $apiKey): array
    {
        $chosen = $this->settings()->models();
        $list = $chosen['voiceModel'] === null ? $this->modelList($apiKey, false) : null;
        $model = $chosen['voiceModel'] ?? ($list['voice'][0]['id'] ?? null);
        if ($model === null) {
            throw new HttpError(409, 'ai_no_voice_model');
        }
        return [$model, $list];
    }

    /** The text model and its effort, and the image model and its quality. */
    public function saveModels(Request $request): Response
    {
        Guard::session($this->app, $request);
        if (!$this->settings()->saveModels($request->json())) {
            throw new HttpError(400, 'invalid_field', 'Unknown model, effort or quality.');
        }
        return $this->saved();
    }

    /** The book's details as the AI fills and corrects them; the editor shows them before applying. */
    public function metadata(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        return Response::json($this->answer('ai/metadata', $request->json(), $session));
    }

    /** What metadata answers, also for a conversation's work on the server. */
    private function metadataAnswer(array $data, array $session): array
    {
        $bookId = $this->requireBook($data['id'] ?? null);
        $draft = $this->draft($data);
        $prompt = $this->prompt($data);
        $key = Guard::libraryKey($this->app, $session);
        $service = $this->service($key, 'metadata');
        $language = $this->textLanguage($data);
        $books = new Books($this->app->pdo());
        $tags = MetadataStandard::libraryTags($books);
        $sample = $this->sample($books->get($bookId), $key);
        $references = $this->styleReferences($data['references'] ?? null, [$bookId]);
        // With it, a word for the person on where the details came from, which the conversation beside the preview starts with.
        $noteLanguage = isset($data['uiLanguage']) ? $this->uiLanguage($data) : null;
        $preview = $this->call(static fn (): array => $service->metadataPreview($draft, $prompt, $language, $tags, $sample, $references, $noteLanguage));
        $note = $preview['note'] ?? null;
        unset($preview['note']);
        return (['preview' => $preview, 'note' => $note !== '' ? $note : null]);
    }

    /**
     * The conversation beside a book's preview: the person's newest message,
     * answered with the book as the editor has it, their notes and the books
     * chosen as its style, and every preview, message and answer so far,
     * which the page keeps and sends each time in the same order. An answer
     * that changes something brings the whole preview again; nothing is
     * saved until the person applies it.
     */
    public function metadataChat(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        return Response::json($this->answer('ai/metadata-chat', $request->json(), $session));
    }

    /** What metadataChat answers, also for a conversation's work on the server. */
    private function metadataChatAnswer(array $data, array $session): array
    {
        $bookId = $this->requireBook($data['id'] ?? null);
        $draft = $this->draft($data);
        $prompt = $this->prompt($data);
        $entries = $data['log'] ?? null;
        if (!is_array($entries) || $entries === [] || !array_is_list($entries) || count($entries) > self::MAX_CHAT_ENTRIES) {
            throw new HttpError(400, 'invalid_field', 'log must list the conversation.', ['field' => 'log']);
        }
        $text = static fn (mixed $value): string => is_string($value) ? trim(mb_substr($value, 0, CoverDesign::MAX_CHAT_TEXT)) : '';
        $log = [];
        foreach ($entries as $entry) {
            $kind = is_array($entry) ? ($entry['kind'] ?? null) : null;
            $preview = is_array($entry['preview'] ?? null) && is_string($entry['preview']['title'] ?? null) ? $entry['preview'] : null;
            if ($kind === 'user' && $text($entry['text'] ?? null) !== '') {
                $log[] = ['kind' => 'user', 'text' => $text($entry['text'])];
            } elseif ($kind === 'assistant') {
                $log[] = ['kind' => 'assistant', 'text' => $text($entry['text'] ?? null), 'preview' => $preview];
            } elseif ($kind === 'preview' && $preview !== null) {
                $log[] = ['kind' => 'preview', 'note' => $text($entry['note'] ?? null), 'preview' => $preview];
            }
        }
        if ($log === [] || end($log)['kind'] !== 'user') {
            throw new HttpError(400, 'invalid_field', 'The conversation must end with a message.', ['field' => 'log']);
        }
        $key = Guard::libraryKey($this->app, $session);
        $service = $this->service($key, 'metadata');
        $language = $this->textLanguage($data);
        $books = new Books($this->app->pdo());
        $tags = MetadataStandard::libraryTags($books);
        $sample = $this->sample($books->get($bookId), $key);
        $references = $this->styleReferences($data['references'] ?? null, [$bookId]);
        $shown = $this->uiLanguage($data);
        return (['answer' => $this->call(static fn (): array => $service->metadataChat($draft, $prompt, $language, $tags, $sample, $references, $log, $shown))]);
    }

    /**
     * One step of the conversation about a book in the reader: the reader's
     * new message, or the answers of the tools the model asked for, after
     * the conversation so far. The book's text stays in the browser; only
     * what the tools found goes to OpenAI, as far as the reading limit.
     */
    public function bookChat(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $bookId = $this->requireBook($data['id'] ?? null);
        $history = BookChat::history($data['items'] ?? []);
        if ($history === null) {
            throw new HttpError(400, 'invalid_field', 'items must be the conversation.', ['field' => 'items']);
        }
        $sections = $data['sections'] ?? null;
        if (!is_int($sections) || $sections < 1 || $sections > 10000) {
            throw new HttpError(400, 'invalid_field', 'sections must count the book\'s sections.', ['field' => 'sections']);
        }
        if (array_key_exists('message', $data)) {
            $added = [$this->bookChatMessage($data['message'], $sections)];
        } else {
            $added = BookChat::outputs($data['outputs'] ?? null);
            if ($added === null || $history === []) {
                throw new HttpError(400, 'invalid_field', 'Send a message or the answers of the tools.', ['field' => 'outputs']);
            }
        }
        $key = Guard::libraryKey($this->app, $session);
        $service = $this->service($key, 'chat');
        $metadata = (new Books($this->app->pdo()))->get($bookId)['metadata'];
        $book = ['title' => $metadata['title'], 'authors' => $metadata['authors'], 'language' => $metadata['language'], 'series' => $metadata['seriesName']];
        $answer = $this->call(static fn (): array => $service->bookChat($book, $sections, [...$history, ...$added], BookChat::cacheKey($bookId)));
        $answer['items'] = [...$added, ...$answer['items']];
        return Response::json(['answer' => $answer]);
    }

    /** The reader's message: what they wrote, the passage they selected, where they are and how far the model may look. */
    private function bookChatMessage(mixed $message, int $sections): array
    {
        $invalid = static fn (string $what): HttpError => new HttpError(400, 'invalid_field', $what, ['field' => 'message']);
        if (!is_array($message)) {
            throw $invalid('message must be an object.');
        }
        $text = $message['text'] ?? '';
        $quote = $message['quote'] ?? null;
        $quoteSection = $message['quoteSection'] ?? null;
        $at = $message['at'] ?? null;
        if (!is_string($text) || mb_strlen($text) > BookChat::MAX_TEXT || ($quote !== null && (!is_string($quote) || mb_strlen($quote) > BookChat::MAX_QUOTE))
            || ($quoteSection !== null && (!is_int($quoteSection) || $quoteSection < 1 || $quoteSection > $sections))) {
            throw $invalid('The message or the passage is too long.');
        }
        $quote = $quote === null ? null : trim((string) preg_replace('/\s+/u', ' ', $quote));
        if (trim($text) === '' && ($quote === null || $quote === '')) {
            throw $invalid('The message is empty.');
        }
        return BookChat::message(trim($text), $quote, $quoteSection, $this->readingAt($at, $sections, 'message'), ($message['wholeBook'] ?? false) === true);
    }

    /**
     * Where the reader is, as the page says: the section (from 1), its title,
     * how far into the book, and the furthest section read.
     *
     * @return array{section: int, title: string, percent: int, readTo: int}
     */
    private function readingAt(mixed $at, int $sections, string $field): array
    {
        $invalid = static fn (string $what): HttpError => new HttpError(400, 'invalid_field', $what, ['field' => $field]);
        if (!is_array($at) || !is_int($at['section'] ?? null) || $at['section'] < 1 || $at['section'] > $sections
            || !is_int($at['percent'] ?? null) || $at['percent'] < 0 || $at['percent'] > 100 || !is_string($at['title'] ?? '')) {
            throw $invalid('at must say where the reader is.');
        }
        $readTo = $at['readTo'] ?? $at['section'];
        if (!is_int($readTo) || $readTo < $at['section'] || $readTo > $sections) {
            throw $invalid('at.readTo must be a section from the one being read.');
        }
        $title = mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) ($at['title'] ?? ''))), 0, 200);
        return ['section' => $at['section'], 'title' => $title, 'percent' => $at['percent'], 'readTo' => $readTo];
    }

    /**
     * A voice conversation about the book in the reader, with OpenAI or
     * Gemini as Settings chose. OpenAI: the browser's offer goes to OpenAI
     * with the session (the voice model, language and voice of Settings, the
     * book, where the reader is), sent with the key, which stays here; the
     * answer goes back, and the sound and the events then go between the
     * browser and OpenAI. Gemini: the same session goes in a token for one
     * conversation, made with the key, which stays here; the browser opens
     * the Live API's socket with it. The tools run in the page, as in the
     * written conversation.
     */
    public function voiceCall(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $bookId = $this->requireBook($data['id'] ?? null);
        $sections = $data['sections'] ?? null;
        if (!is_int($sections) || $sections < 1 || $sections > 10000) {
            throw new HttpError(400, 'invalid_field', 'sections must count the book\'s sections.', ['field' => 'sections']);
        }
        $at = $this->readingAt($data['at'] ?? null, $sections, 'at');
        $quote = $data['quote'] ?? null;
        if ($quote !== null && (!is_string($quote) || mb_strlen($quote) > BookChat::MAX_QUOTE)) {
            throw new HttpError(400, 'invalid_field', 'The passage is too long.', ['field' => 'quote']);
        }
        $recent = [];
        foreach (is_array($data['recent'] ?? null) ? array_slice($data['recent'], -8) : [] as $line) {
            if (is_array($line) && in_array($line['who'] ?? null, ['me', 'ai'], true) && is_string($line['text'] ?? null) && trim($line['text']) !== '') {
                $recent[] = ['who' => $line['who'], 'text' => mb_substr(trim((string) preg_replace('/\s+/u', ' ', $line['text'])), 0, 800)];
            }
        }
        $key = Guard::libraryKey($this->app, $session);
        $chosen = $this->settings()->models();
        $metadata = (new Books($this->app->pdo()))->get($bookId)['metadata'];
        $book = ['title' => $metadata['title'], 'authors' => $metadata['authors'], 'language' => $metadata['language'], 'series' => $metadata['seriesName']];
        // The language chosen for the voice, the book's, or the page's.
        $tag = match ($chosen['voiceLanguage']) {
            '' => $this->uiLanguage($data),
            'book' => $metadata['language'] ?? $this->uiLanguage($data),
            default => $chosen['voiceLanguage'],
        };
        $quote = $quote === null ? null : trim((string) preg_replace('/\s+/u', ' ', $quote));
        if ($this->settings()->voiceProvider() === 'gemini') {
            // Gemini's Live API: the page talks with it over a socket, with a token that holds the whole setup.
            [$apiKey, $model] = $this->liveModel($key);
            $language = VoiceSamples::language($tag);
            $setup = BookChat::liveSetup($book, $sections, $model, $chosen['geminiVoice'], VoiceSamples::name($language), VoiceSamples::liveLocale($language),
                $at, ($data['wholeBook'] ?? false) === true, $quote, $recent);
            $token = $this->call(fn (): string => (new Gemini($apiKey, $this->app->openAiPost))->liveToken($setup));
            return Response::json(['provider' => 'gemini', 'token' => $token, 'socket' => Gemini::LIVE_SOCKET, 'model' => $model, 'voice' => $chosen['geminiVoice']]);
        }
        $offer = self::offer($data);
        $apiKey = $this->apiKey($key);
        [$model, $list] = $this->voiceModel($apiKey);
        $transcribe = ($list ?? $this->modelList($apiKey, false))['transcribe'][0]['id'] ?? OpenAi::FALLBACK_TRANSCRIBE;
        $config = BookChat::voiceSession($book, $sections, $model, $chosen['voice'], VoiceSamples::name(VoiceSamples::language($tag)), $transcribe,
            $at, ($data['wholeBook'] ?? false) === true, $quote, $recent);
        $answer = $this->call(fn (): string => (new OpenAi($apiKey, $this->app->openAiPost))->realtimeCall($offer, $config));
        return Response::json(['sdp' => $answer, 'model' => $model, 'voice' => $chosen['voice']]);
    }

    /**
     * Books of a batch filled in from what each has now, with books of the
     * batch already filled in as examples, so a series comes out alike. The
     * page asks for one book at a time (each request waits for OpenAI, which
     * takes long with a web search); up to BATCH_BOOKS can go together. It
     * shows the previews; nothing is saved until the person applies them.
     */
    public function metadataBatch(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        return Response::json($this->answer('ai/metadata-batch', $request->json(), $session));
    }

    /** What metadataBatch answers, also for a conversation's work on the server. */
    private function metadataBatchAnswer(array $data, array $session): array
    {
        $ids = $data['ids'] ?? null;
        if (!is_array($ids) || $ids === [] || count($ids) > self::BATCH_BOOKS || !array_is_list($ids)) {
            throw new HttpError(400, 'invalid_field', 'ids must list 1 to ' . self::BATCH_BOOKS . ' books.', ['field' => 'ids']);
        }
        $books = new Books($this->app->pdo());
        $current = [];
        $found = [];
        foreach ($ids as $id) {
            $book = is_string($id) && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $id) === 1 ? $books->get($id) : null;
            if ($book === null || $book['book']['trashedAt'] !== null) {
                throw new HttpError(404, 'book_not_found');
            }
            $current[$id] = self::drafted($data, $id) ?? Fields::sanitize($book['metadata']);
            $found[$id] = $book;
        }
        $examples = [];
        foreach (is_array($data['examples'] ?? null) ? array_slice(array_values($data['examples']), 0, self::BATCH_EXAMPLES) : [] as $example) {
            if (is_array($example)) {
                $clean = Fields::sanitize($example);
                if ($clean['title'] !== '') {
                    $examples[] = $clean;
                }
            }
        }
        $prompt = $this->prompt($data);
        $key = Guard::libraryKey($this->app, $session);
        $service = $this->service($key, 'metadata');
        $language = $this->textLanguage($data);
        $tags = MetadataStandard::libraryTags($books);
        $samples = [];
        foreach ($found as $id => $book) {
            $sample = $this->sample($book, $key);
            if ($sample !== null) {
                $samples[$id] = $sample;
            }
        }
        $references = $this->styleReferences($data['references'] ?? null, array_keys($current));
        $research = ($data['research'] ?? false) === true ? $this->research($data, $current) : [];
        $briefs = [];
        $previews = $this->call(static function () use ($service, $current, $prompt, $language, $tags, $examples, $samples, $references, $research, &$briefs): array {
            return $service->metadataBatchPreview($current, $prompt, $language, $tags, $examples, $samples, $references, $research, $briefs);
        });
        $answer = [];
        $kept = new CoverBriefs($this->app->pdo());
        foreach ($current as $id => $metadata) {
            $entry = ['id' => $id, 'current' => $metadata, 'preview' => $previews[$id] ?? null];
            if (array_key_exists($id, $research)) {
                // Searched for with the details: kept for the covers, for the book as it will be saved.
                if (isset($briefs[$id])) {
                    $kept->put($id, $entry['preview'] ?? $metadata, $briefs[$id], '', $this->uiLanguage($data), gmdate('Y-m-d\TH:i:s\Z', $this->app->now()));
                }
                $entry['brief'] = $research[$id] ?? $briefs[$id] ?? null;
            }
            $answer[] = $entry;
        }
        return (['books' => $answer]);
    }

    /**
     * The research on each book for its cover that is known already: what the
     * page sent (a conversation's), or what was kept for the book (unless it
     * starts over); null for a book to research with its details.
     *
     * @param array<string, array> $current
     * @return array<string, ?string>
     */
    private function research(array $data, array $current): array
    {
        $given = is_array($data['briefs'] ?? null) ? $data['briefs'] : [];
        $kept = new CoverBriefs($this->app->pdo());
        $language = $this->uiLanguage($data);
        $research = [];
        foreach ($current as $id => $metadata) {
            $brief = is_string($given[$id] ?? null) && trim($given[$id]) !== '' ? mb_substr(trim($given[$id]), 0, CoverDesign::MAX_BRIEF) : null;
            $research[$id] = $brief ?? (($data['again'] ?? false) === true ? null : ($kept->get($id, $metadata, $language)['brief'] ?? null));
        }
        return $research;
    }

    /** A book's details as the page has them now (edited, not saved yet), when it sent them. */
    private static function drafted(array $data, string $id): ?array
    {
        $draft = is_array($data['drafts'] ?? null) ? ($data['drafts'][$id] ?? null) : null;
        if (!is_array($draft)) {
            return null;
        }
        $clean = Fields::sanitize($draft);
        return $clean['title'] === '' ? null : $clean;
    }

    /**
     * The conversation beside a batch's previews: the person's newest
     * message, answered with every book of the batch as it is now, their
     * notes and the books chosen as the style, and every round of previews,
     * message and answer so far, which the page keeps and sends each time in
     * the same order. An answer that changes books brings each of them whole;
     * nothing is saved until the person applies them.
     */
    public function metadataBatchChat(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        return Response::json($this->answer('ai/metadata-batch-chat', $request->json(), $session));
    }

    /** What metadataBatchChat answers, also for a conversation's work on the server. */
    private function metadataBatchChatAnswer(array $data, array $session): array
    {
        $ids = $data['ids'] ?? null;
        if (!is_array($ids) || $ids === [] || count($ids) > self::MAX_SET || !array_is_list($ids)) {
            throw new HttpError(400, 'invalid_field', 'ids must list 1 to ' . self::MAX_SET . ' books.', ['field' => 'ids']);
        }
        $books = new Books($this->app->pdo());
        $current = [];
        foreach ($ids as $id) {
            $book = is_string($id) && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $id) === 1 ? $books->get($id) : null;
            if ($book === null || $book['book']['trashedAt'] !== null) {
                throw new HttpError(404, 'book_not_found');
            }
            $current[$id] = self::drafted($data, $id) ?? Fields::sanitize($book['metadata']);
        }
        $entries = $data['log'] ?? null;
        if (!is_array($entries) || $entries === [] || !array_is_list($entries) || count($entries) > self::MAX_CHAT_ENTRIES) {
            throw new HttpError(400, 'invalid_field', 'log must list the conversation.', ['field' => 'log']);
        }
        $text = static fn (mixed $value): string => is_string($value) ? trim(mb_substr($value, 0, CoverDesign::MAX_CHAT_TEXT)) : '';
        // The previews of an entry, by id, for books of the batch only.
        $previews = static function (mixed $list) use ($current): array {
            $found = [];
            foreach (is_array($list) ? array_slice(array_values($list), 0, self::MAX_SET) : [] as $item) {
                $id = is_array($item) && is_string($item['id'] ?? null) ? $item['id'] : null;
                if ($id !== null && isset($current[$id]) && is_array($item['preview'] ?? null) && is_string($item['preview']['title'] ?? null)) {
                    $found[$id] = $item['preview'];
                }
            }
            return $found;
        };
        $log = [];
        foreach ($entries as $entry) {
            $kind = is_array($entry) ? ($entry['kind'] ?? null) : null;
            if ($kind === 'user' && $text($entry['text'] ?? null) !== '') {
                $log[] = ['kind' => 'user', 'text' => $text($entry['text'])];
            } elseif ($kind === 'assistant') {
                $log[] = ['kind' => 'assistant', 'text' => $text($entry['text'] ?? null), 'books' => $previews($entry['books'] ?? null)];
            } elseif ($kind === 'previews' && ($found = $previews($entry['books'] ?? null)) !== []) {
                $log[] = ['kind' => 'previews', 'books' => $found];
            }
        }
        if ($log === [] || end($log)['kind'] !== 'user') {
            throw new HttpError(400, 'invalid_field', 'The conversation must end with a message.', ['field' => 'log']);
        }
        $key = Guard::libraryKey($this->app, $session);
        $service = $this->service($key, 'metadata');
        $prompt = $this->prompt($data);
        $language = $this->textLanguage($data);
        $tags = MetadataStandard::libraryTags($books);
        $references = $this->styleReferences($data['references'] ?? null, array_keys($current));
        $shown = $this->uiLanguage($data);
        $answer = $this->call(static fn (): array => $service->metadataBatchChat($current, $prompt, $language, $tags, $references, $log, $shown));
        $changed = [];
        foreach ($answer['books'] as $id => $preview) {
            $changed[] = ['id' => $id, 'preview' => $preview];
        }
        return (['answer' => ['reply' => $answer['reply'], 'books' => $changed]]);
    }

    /**
     * One answer of the conversation about the whole library (LibraryWork):
     * the library as one line per book, the books' whole details only where
     * the AI asked for them, and the conversation so far. What the AI would
     * change comes back checked and in the app's shape, each change with
     * what the field is now; nothing is saved until the person applies it.
     *
     * @return array{answer: array{reply: string, bookIds: list<string>, changes: list<array{bookId: string, field: string, from: mixed, to: mixed}>, lookup: list<string>}, numbers: array<string, int>}
     */
    private function libraryChatAnswer(array $data, array $session): array
    {
        $numbers = [];
        foreach (is_array($data['numbers'] ?? null) ? $data['numbers'] : [] as $id => $number) {
            if (is_string($id) && is_int($number) && $number > 0) {
                $numbers[$id] = $number;
            }
        }
        $entries = $data['log'] ?? null;
        if (!is_array($entries) || $entries === [] || !array_is_list($entries)) {
            throw new HttpError(400, 'invalid_field', 'log must list the conversation.', ['field' => 'log']);
        }
        $catalog = LibraryCatalog::load($this->app, $numbers);
        $numbers = $catalog->numbers();
        $numbered = static function (mixed $ids) use ($numbers): array {
            $list = [];
            foreach (is_array($ids) ? $ids : [] as $id) {
                if (is_string($id) && isset($numbers[$id])) {
                    $list[] = $numbers[$id];
                }
            }
            return array_values(array_unique($list));
        };
        $text = static fn (mixed $value): string => is_string($value) ? trim(mb_substr($value, 0, 8000)) : '';
        $log = [];
        foreach ($entries as $entry) {
            $kind = is_array($entry) ? ($entry['kind'] ?? null) : null;
            if ($kind === 'user' && $text($entry['text'] ?? null) !== '') {
                $log[] = ['kind' => 'user', 'text' => $text($entry['text'])];
            } elseif ($kind === 'look') {
                $ids = array_values(array_filter(is_array($entry['bookIds'] ?? null) ? $entry['bookIds'] : [], 'is_string'));
                $log[] = ['kind' => 'look', 'books' => $numbered($ids), 'details' => $catalog->details($ids)];
            } elseif ($kind === 'assistant') {
                $changes = [];
                foreach (is_array($entry['changes'] ?? null) ? $entry['changes'] : [] as $change) {
                    if (is_array($change) && is_string($change['bookId'] ?? null) && isset($numbers[$change['bookId']])) {
                        $changes[] = ['book' => $numbers[$change['bookId']], 'field' => (string) ($change['field'] ?? ''), 'value' => $change['to'] ?? null];
                    }
                }
                $log[] = ['kind' => 'assistant', 'text' => $text($entry['text'] ?? null), 'books' => $numbered($entry['bookIds'] ?? null),
                    'changes' => $changes, 'applied' => $changes === [] ? null : self::appliedNote($entry, count($changes))];
            }
        }
        if ($log === [] || $log[0]['kind'] !== 'user' || !in_array(end($log)['kind'], ['user', 'look'], true)) {
            throw new HttpError(400, 'invalid_field', 'The conversation must end with a message.', ['field' => 'log']);
        }
        $key = Guard::libraryKey($this->app, $session);
        $service = $this->service($key, 'metadata');
        $books = new Books($this->app->pdo());
        $tags = MetadataStandard::libraryTags($books);
        $shown = $this->uiLanguage($data);
        $language = $this->textLanguage($data);
        $final = ($data['final'] ?? false) === true;
        $answer = $this->call(static fn (): array => $service->libraryChat($catalog->text(), $catalog->count(), $log, $shown, $language, $tags, $final));
        $ids = static function (array $list) use ($catalog): array {
            $found = [];
            foreach ($list as $number) {
                $id = $catalog->idOf($number);
                if ($id !== null && !in_array($id, $found, true)) {
                    $found[] = $id;
                }
            }
            return $found;
        };
        $changes = [];
        foreach ($answer['changes'] as $change) {
            $id = $catalog->idOf($change['book']);
            $checked = $id === null ? null : self::libraryChange($catalog->book($id)['metadata'], $change['field'], $change['value'], $tags);
            if ($checked !== null) {
                // The last word on a book's field is the one that counts.
                $changes[$id . "\n" . $change['field']] = ['bookId' => $id, 'field' => $change['field']] + $checked;
            }
        }
        return ['answer' => ['reply' => $answer['reply'], 'bookIds' => $ids($answer['books']), 'changes' => array_values($changes), 'lookup' => $ids($answer['lookup'])],
            'numbers' => $numbers];
    }

    /** What the person did with the changes of an answer, for the AI to know whether the library shows them. */
    private static function appliedNote(array $entry, int $count): string
    {
        $applied = is_array($entry['applied'] ?? null) ? count($entry['applied']) : 0;
        return match (true) {
            ($entry['undone'] ?? false) === true && $applied === 0 => 'The reader applied these changes, then undid them.',
            $applied === 0 => 'The reader has not applied these changes.',
            $applied >= $count => 'The reader applied these changes; the library above shows them.',
            default => "The reader applied $applied of these $count changes; the library above shows them.",
        };
    }

    /**
     * A change the AI proposed, in the app's shape: from what the field is
     * now to the standard value. Null when it changes nothing or can't be
     * a value of that field.
     *
     * @param list<string> $libraryTags
     * @return array{from: mixed, to: mixed}|null
     */
    private static function libraryChange(array $metadata, string $field, mixed $value, array $libraryTags): ?array
    {
        $from = $metadata[$field] ?? null;
        $text = static fn (mixed $one, int $max = 1000): ?string => is_string($one) && trim($one) !== '' ? mb_substr(trim($one), 0, $max) : null;
        $list = static function (mixed $items) use ($text): array {
            $clean = [];
            foreach (is_array($items) ? $items : [] as $item) {
                $item = $text($item, 500);
                if ($item !== null && !in_array($item, $clean, true)) {
                    $clean[] = $item;
                }
            }
            return $clean;
        };
        switch ($field) {
            case 'authors':
                $to = $list($value);
                return $to === ($from ?? []) ? null : ['from' => $from ?? [], 'to' => $to];
            case 'tags':
                $to = MetadataStandard::standardize(['tags' => $list($value), 'language' => null], $libraryTags)['tags'];
                return $to === ($from ?? []) ? null : ['from' => $from ?? [], 'to' => $to];
            case 'title':
                $to = $text($value);
                return $to === null || $to === $from ? null : ['from' => $from, 'to' => $to];
            case 'seriesIndex':
                $to = $value === null || trim((string) $value) === '' ? null : (is_numeric(trim((string) $value)) ? (float) trim((string) $value) : false);
                if ($to === false || $to !== null && ($to < 0 || $to > 9999)) {
                    return null;
                }
                return $to === ($from === null ? null : (float) $from) ? null : ['from' => $from, 'to' => $to];
            case 'publishedDate':
                $to = $value === null ? null : EpubParser::publicationYearOrNull((string) $value);
                if ($to === null && $text($value) !== null) {
                    return null;
                }
                // Only the year is kept: a date of the same year is already right.
                $now = $from === null ? null : EpubParser::publicationYearOrNull((string) $from);
                return $to === $now ? null : ['from' => $from, 'to' => $to];
            case 'description':
                $to = AboutHtml::clean($text($value, 20000));
                return $to === $from ? null : ['from' => $from, 'to' => $to];
            case 'language':
                $to = $text($value, 64);
                $to = $to === null ? null : (Languages::code($to) ?? $to);
                return $to === $from ? null : ['from' => $from, 'to' => $to];
            case 'isbn':
                $to = $text($value, 64);
                $to = $to === null ? null : ((string) preg_replace('/[^0-9Xx]/', '', $to) ?: $to);
                return $to === $from ? null : ['from' => $from, 'to' => $to];
            default:
                $to = $text($value);
                return $to === $from ? null : ['from' => $from, 'to' => $to];
        }
    }

    /**
     * What the AI learned about the book on the web for its covers, and a
     * sentence or two about it for the person in the page's language; the
     * page asks once per book and sends the research with each cover it
     * draws. It is kept with the book, and searched again only when the
     * title, authors or series change.
     */
    public function coverBrief(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        return Response::json($this->answer('ai/cover-brief', $request->json(), $session));
    }

    /** What coverBrief answers, also for a conversation's work on the server. */
    private function coverBriefAnswer(array $data, array $session): array
    {
        $bookId = $this->requireBook($data['id'] ?? null);
        $draft = $this->draft($data);
        $language = $this->uiLanguage($data);
        $briefs = new CoverBriefs($this->app->pdo());
        // A conversation started over asks for the research again, in place of the one kept.
        $kept = ($data['again'] ?? false) === true ? null : $briefs->get($bookId, $draft, $language);
        if ($kept !== null) {
            return ($kept + ['kept' => true]);
        }
        $service = $this->service(Guard::libraryKey($this->app, $session));
        $research = $this->call(static fn (): array => $service->coverBrief($draft, $language));
        $briefs->put($bookId, $draft, $research['brief'], $research['summary'], $language, gmdate('Y-m-d\TH:i:s\Z', $this->app->now()));
        return (['brief' => $research['brief'], 'summary' => $research['summary'] !== '' ? $research['summary'] : null, 'kept' => false]);
    }

    /**
     * The conversation beside the covers: the person's newest message,
     * answered with what the AI knows of the book, their choices, and every
     * message and cover so far (as small previews of the covers' history),
     * which the page keeps and sends each time in the same order. The answer
     * says what to draw again, if anything; the page then draws it as any
     * other cover, so nothing is drawn here.
     */
    public function coverChat(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        return Response::json($this->answer('ai/cover-chat', $request->json(), $session));
    }

    /** What coverChat answers, also for a conversation's work on the server. */
    private function coverChatAnswer(array $data, array $session): array
    {
        $bookId = $this->requireBook($data['id'] ?? null);
        $draft = $this->draft($data);
        $key = Guard::libraryKey($this->app, $session);
        [$log, $versions] = $this->chatLog($data['log'] ?? null, $bookId, $key);
        $pasted = $this->pasted($data['images'] ?? null, $key);
        $plan = CoverDesign::plan($data['plan'] ?? null);
        $chosen = $this->referenceTitles($data['references'] ?? null);
        $series = trim((string) ($draft['seriesName'] ?? ''));
        $index = $draft['seriesIndex'] ?? null;
        $book = [
            'Title: ' . $draft['title'],
            'Subtitle: ' . ($draft['subtitle'] ?? ''),
            'Author(s): ' . implode(', ', $draft['authors']),
            'Series: ' . $series . ($index === null ? '' : ' #' . rtrim(rtrim(sprintf('%.2F', (float) $index), '0'), '.')),
            'About, spoiler-free: ' . ($draft['description'] ?? ''),
        ];
        $context = CoverDesign::chatContext($book,
            is_string($data['brief'] ?? null) ? mb_substr($data['brief'], 0, CoverDesign::MAX_BRIEF) : null,
            CoverDesign::tags($data['tags'] ?? null),
            is_string($data['notes'] ?? null) ? mb_substr($data['notes'], 0, CoverDesign::MAX_NOTES) : null,
            $plan === null ? [] : CoverDesign::planLines($plan, $bookId), $chosen, $this->uiLanguage($data), ($data['current'] ?? false) === true);
        $service = $this->service($key);
        $answer = $this->call(static fn (): array => $service->coverChat($context, $log, $versions, $pasted));
        return ['answer' => $this->saveAgentPreset($answer)];
    }

    /** Draft only. Saving goes through the same editor and route as a handmade combination. */
    public function coverPresetFromDescription(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $description = trim(Guard::string($data, 'description', CoverPresets::MAX_NOTES * 4));
        if ($description === '' || mb_strlen($description) > CoverPresets::MAX_NOTES) {
            throw new HttpError(400, 'invalid_field', 'Enter a style description of up to 500 characters.', ['field' => 'description']);
        }
        $service = $this->service(Guard::libraryKey($this->app, $session));
        $language = $this->uiLanguage($data);
        $draft = $this->call(static fn (): array => $service->designCoverPreset($description, $language));
        return Response::json(['draft' => $draft]);
    }

    /** Lists the account's saved cover style combinations and hidden built-in starter keys. */
    public function coverPresets(Request $request): Response
    {
        Guard::session($this->app, $request);
        return Response::json(['presets' => (new CoverPresets($this->app->settings()))->all()]);
    }

    /** Creates, updates, deletes or restores the account's saved cover style combinations. */
    public function saveCoverPresets(Request $request): Response
    {
        Guard::session($this->app, $request);
        $data = $request->json();
        $action = Guard::string($data, 'action', 32);
        $presets = new CoverPresets($this->app->settings());
        return Response::json(match ($action) {
            'save' => $presets->save($data),
            'delete' => $presets->delete(Guard::string($data, 'id', 80)),
            'restore' => $presets->restoreDefaults(),
            default => throw new HttpError(400, 'invalid_field', 'action must be save, delete or restore.', ['field' => 'action']),
        });
    }

    /**
     * Uses the AI text model to distil a reusable, book-agnostic style combination
     * draft ({name, tags, notes}) from a drawn cover or series set in a conversation.
     */
    public function coverPresetFromCover(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $key = Guard::libraryKey($this->app, $session);
        $data = $request->json();
        $id = Guard::string($data, 'id', 64);
        $found = $id === '' ? null : (new Conversations($this->app->pdo()))->get($id, $key);
        if ($found === null) {
            throw new HttpError(404, 'conversation_not_found');
        }
        $option = is_string($data['option'] ?? null) && $data['option'] !== '' ? $data['option'] : null;
        $set = is_string($data['set'] ?? null) && $data['set'] !== '' ? $data['set'] : null;
        $book = is_string($data['book'] ?? null) && $data['book'] !== '' ? $data['book'] : null;
        $source = match ($found['kind']) {
            'covers' => $option !== null ? (new CoversWork())->presetSourceOf($found['state'], $option) : null,
            'series-covers' => $set !== null ? (new SeriesWork())->presetSourceOf($found['state'], $set, $book) : null,
            'edit' => (new EditWork())->presetSourceOf($found['state'], $option, $set, $book),
            default => null,
        };
        if ($source === null) {
            throw new HttpError(404, 'not_found', 'Cover not found in this conversation.');
        }
        $preview = null;
        if (is_string($source['history'] ?? null) && is_string($source['bookId'] ?? null)) {
            $entry = $this->history()->get($source['history']);
            if ($entry !== null && $entry['bookId'] === $source['bookId']) {
                $preview = (new BlobStore($this->app->pdo(), $this->app->libraryDir()))->readString($entry['thumb'], $key, EpubArchive::ENTRY_BYTES);
            }
        }
        if ($preview === null && is_string($source['candidateId'] ?? null) && is_string($source['bookId'] ?? null)) {
            $kept = $this->candidates()->get($source['candidateId'], $source['bookId'], $key);
            if ($kept !== null) {
                $preview = $kept['bytes'];
            }
        }
        $service = $this->service($key);
        $language = $this->uiLanguage($data);
        $draft = $this->call(static fn (): array => $service->distillCoverPreset($source, $preview, $language));
        if (($data['save'] ?? false) === true) {
            return Response::json((new CoverPresets($this->app->settings()))->save($draft) + ['draft' => $draft]);
        }
        return Response::json(['draft' => $draft]);
    }

    /** Persists an agent-created style preset returned by cover chat into the account's Settings. */
    private function saveAgentPreset(array $answer): array
    {
        if (!is_array($answer['preset'] ?? null)) {
            return $answer;
        }
        try {
            $answer['preset'] = (new CoverPresets($this->app->settings()))->save($answer['preset'])['preset'];
        } catch (HttpError) {
            // If the account already reached MAX_PRESETS, still return the distilled preset in chat without failing the reply.
        }
        return $answer;
    }

    /**
     * The conversation as the page sends it, in order: the person's messages,
     * the AI's answers, and the covers drawn, each with the preview of its
     * entry in the book's history (the newest MAX_CHAT_PREVIEWS only); it ends
     * with the person's newest message.
     *
     * @return array{0: list<array>, 1: list<int>} the log, and the numbers of the versions in it
     */
    private function chatLog(mixed $entries, string $bookId, LibraryKey $key): array
    {
        if (!is_array($entries) || $entries === [] || !array_is_list($entries) || count($entries) > self::MAX_CHAT_ENTRIES) {
            throw new HttpError(400, 'invalid_field', 'log must list the conversation.', ['field' => 'log']);
        }
        $text = static fn (mixed $value): string => is_string($value) ? trim(mb_substr($value, 0, CoverDesign::MAX_CHAT_TEXT)) : '';
        $log = [];
        $versions = [];
        foreach ($entries as $entry) {
            $kind = is_array($entry) ? ($entry['kind'] ?? null) : null;
            if ($kind === 'user' && $text($entry['text'] ?? null) !== '') {
                $log[] = ['kind' => 'user', 'text' => $text($entry['text']), 'images' => $entry['images'] ?? null];
            } elseif ($kind === 'assistant') {
                $answer = CoverDesign::chatAnswer(['reply' => $entry['text'] ?? '', 'redraw' => $entry['redraw'] ?? [], 'preset' => $entry['preset'] ?? null], $versions);
                if ($answer !== null) {
                    $log[] = ['kind' => 'assistant', 'answer' => $answer];
                }
            } elseif ($kind === 'covers' && is_array($entry['covers'] ?? null)) {
                $covers = [];
                foreach (array_slice(array_values($entry['covers']), 0, 2 * CoverDesign::MAX_VERSIONS) as $cover) {
                    $number = is_array($cover) && is_int($cover['number'] ?? null) && $cover['number'] > 0 ? $cover['number'] : null;
                    if ($number === null) {
                        continue;
                    }
                    $verdict = $cover['review']['verdict'] ?? null;
                    $covers[] = [
                        'number' => $number,
                        'from' => is_int($cover['from'] ?? null) && in_array($cover['from'], $versions, true) ? $cover['from'] : 0,
                        'label' => is_string($cover['label'] ?? null) ? trim(mb_substr($cover['label'], 0, 80)) : '',
                        'verdict' => in_array($verdict, ['ok', 'fix', 'unchecked'], true) ? $verdict : null,
                        'note' => is_string($cover['review']['note'] ?? null) ? trim(mb_substr($cover['review']['note'], 0, 400)) : '',
                        'history' => is_string($cover['history'] ?? null) ? $cover['history'] : null,
                        'preview' => null,
                    ];
                    $versions[] = $number;
                }
                if ($covers !== []) {
                    $log[] = ['kind' => 'covers', 'covers' => $covers];
                }
            }
        }
        if ($log === [] || end($log)['kind'] !== 'user') {
            throw new HttpError(400, 'invalid_field', 'The conversation must end with a message.', ['field' => 'log']);
        }
        $log = $this->messageImages($log, $key);
        // The newest covers go as previews; the older ones by their words only.
        $history = $this->history();
        $blobs = new BlobStore($this->app->pdo(), $this->app->libraryDir());
        $left = self::MAX_CHAT_PREVIEWS;
        for ($at = count($log) - 1; $at >= 0 && $left > 0; $at--) {
            if ($log[$at]['kind'] !== 'covers') {
                continue;
            }
            for ($one = count($log[$at]['covers']) - 1; $one >= 0 && $left > 0; $one--) {
                $left--;
                $entry = $log[$at]['covers'][$one]['history'] === null ? null : $history->get($log[$at]['covers'][$one]['history']);
                if ($entry !== null && $entry['bookId'] === $bookId) {
                    $log[$at]['covers'][$one]['preview'] = $blobs->readString($entry['thumb'], $key, EpubArchive::ENTRY_BYTES);
                }
            }
        }
        return [$log, array_values(array_unique($versions))];
    }

    /**
     * What a route of the AI answers, for the work of a conversation that
     * runs on the server (AiConversationController): the same answer the
     * page would get from the route, with the same session.
     *
     * @param array{idHash: string, userId: string, csrf: string, token: string, vault: ?string, account: \Foliore\Accounts\Account} $session
     */
    public function answer(string $route, array $data, array $session): array
    {
        $this->lastService = null;
        $answer = match ($route) {
            'ai/metadata' => $this->metadataAnswer($data, $session),
            'ai/metadata-chat' => $this->metadataChatAnswer($data, $session),
            'ai/metadata-batch' => $this->metadataBatchAnswer($data, $session),
            'ai/metadata-batch-chat' => $this->metadataBatchChatAnswer($data, $session),
            'ai/library-chat' => $this->libraryChatAnswer($data, $session),
            'ai/cover-brief' => $this->coverBriefAnswer($data, $session),
            'ai/cover-chat' => $this->coverChatAnswer($data, $session),
            'ai/series-cover-chat' => $this->seriesCoverChatAnswer($data, $session),
            'ai/cover-plan' => $this->coverPlanAnswer($data, $session),
            'ai/cover-themes' => $this->coverThemesAnswer($data, $session),
            'ai/generate-cover' => $this->generateCoverAnswer($data, $session),
            default => throw new \LogicException('No such AI route: ' . $route),
        };
        return $this->lastService === null ? $answer : $answer + self::search($this->lastService);
    }

    /**
     * Google's search suggestions of what Gemini found on Google for an
     * answer ("search"), which its terms ask to show with it; none for
     * another provider.
     *
     * @return array{search?: list<string>}
     */
    private static function search(AiService $service): array
    {
        $suggestions = $service->suggestions();
        return $suggestions === [] ? [] : ['search' => $suggestions];
    }

    /** The images the person pasted in their messages go with them, the newest MAX_CHAT_PASTED only. */
    private function messageImages(array $log, LibraryKey $key): array
    {
        $left = CoverDesign::MAX_CHAT_PASTED;
        for ($at = count($log) - 1; $at >= 0; $at--) {
            if ($log[$at]['kind'] === 'user') {
                $images = $left > 0 ? $this->pasted($log[$at]['images'], $key) : [];
                $log[$at]['images'] = array_slice($images, 0, $left);
                $left -= count($log[$at]['images']);
            }
        }
        return $log;
    }

    /**
     * The titles of the covers the person chose from the library as the
     * series' look, for the conversation to know them by.
     *
     * @return list<string>
     */
    private function referenceTitles(mixed $ids): array
    {
        $books = new Books($this->app->pdo());
        $titles = [];
        foreach (is_array($ids) ? array_slice(array_values(array_unique(array_filter($ids, 'is_string'))), 0, CoverDesign::MAX_REFERENCES) : [] as $id) {
            $titles[] = (string) ($books->get($this->requireBook($id))['metadata']['title'] ?? '');
        }
        return $titles;
    }

    /**
     * The conversation beside a series' covers in "Edit in batch": the
     * same as beside a book's, with sets in place of versions. The page
     * sends the books in the order of the sets, each with its details as
     * the covers were drawn from them; an answer either draws new sets or
     * some covers again in their set.
     */
    public function seriesCoverChat(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        return Response::json($this->answer('ai/series-cover-chat', $request->json(), $session));
    }

    /** What seriesCoverChat answers, also for a conversation's work on the server. */
    private function seriesCoverChatAnswer(array $data, array $session): array
    {
        $list = $data['books'] ?? null;
        if (!is_array($list) || $list === [] || !array_is_list($list) || count($list) > self::MAX_SET) {
            throw new HttpError(400, 'invalid_field', 'books must list 1 to ' . self::MAX_SET . ' books.', ['field' => 'books']);
        }
        $ids = [];
        $lines = [];
        foreach ($list as $index => $item) {
            $ids[] = $this->requireBook(is_array($item) ? ($item['id'] ?? null) : null);
            $lines[] = CoverDesign::seriesBookLine($index + 1, $this->draft(is_array($item) ? $item : []));
        }
        $key = Guard::libraryKey($this->app, $session);
        [$log, $sets] = $this->seriesChatLog($data['log'] ?? null, $ids, $key);
        $pasted = $this->pasted($data['images'] ?? null, $key);
        $cohesion = is_string($data['cohesion'] ?? null) ? CoverDesign::cohesion($data['cohesion']) : null;
        $volumeNumbers = array_key_exists('volumeNumbers', $data) ? ($data['volumeNumbers'] === true) : null;
        $context = CoverDesign::seriesChatContext($lines, CoverDesign::tags($data['tags'] ?? null),
            is_string($data['notes'] ?? null) ? mb_substr($data['notes'], 0, CoverDesign::MAX_NOTES) : null,
            $this->referenceTitles($data['references'] ?? null), $this->uiLanguage($data), $cohesion, $volumeNumbers, ($data['current'] ?? false) === true,
            CoverDesign::volumeStyle($data['volumeStyle'] ?? null));
        $service = $this->service($key);
        $count = count($ids);
        $answer = $this->call(static fn (): array => $service->seriesCoverChat($context, $log, $sets, $count, $pasted));
        return ['answer' => $this->saveAgentPreset($answer)];
    }

    /**
     * The series' conversation as the page sends it, in order: the person's
     * messages, the AI's answers, and the sets drawn, each cover with the
     * preview of its entry in its book's history (the newest
     * MAX_SERIES_CHAT_PREVIEWS only); it ends with the person's message.
     *
     * @param list<string> $ids the books, in the order the sets number them
     * @return array{0: list<array>, 1: list<int>} the log, and the numbers of the sets in it
     */
    private function seriesChatLog(mixed $entries, array $ids, LibraryKey $key): array
    {
        if (!is_array($entries) || $entries === [] || !array_is_list($entries) || count($entries) > self::MAX_CHAT_ENTRIES) {
            throw new HttpError(400, 'invalid_field', 'log must list the conversation.', ['field' => 'log']);
        }
        $text = static fn (mixed $value, int $max = CoverDesign::MAX_CHAT_TEXT): string => is_string($value) ? trim(mb_substr($value, 0, $max)) : '';
        $log = [];
        $numbers = [];
        foreach ($entries as $entry) {
            $kind = is_array($entry) ? ($entry['kind'] ?? null) : null;
            if ($kind === 'user' && $text($entry['text'] ?? null) !== '') {
                $log[] = ['kind' => 'user', 'text' => $text($entry['text']), 'images' => $entry['images'] ?? null];
            } elseif ($kind === 'assistant') {
                $answer = CoverDesign::seriesChatAnswer(['reply' => $entry['text'] ?? '', 'redraw' => $entry['redraw'] ?? [], 'preset' => $entry['preset'] ?? null], $numbers, count($ids));
                if ($answer !== null) {
                    $log[] = ['kind' => 'assistant', 'answer' => $answer];
                }
            } elseif ($kind === 'sets' && is_array($entry['sets'] ?? null)) {
                $sets = [];
                foreach (array_slice(array_values($entry['sets']), 0, 2 * CoverDesign::MAX_VERSIONS) as $set) {
                    $number = is_array($set) && is_int($set['number'] ?? null) && $set['number'] > 0 ? $set['number'] : null;
                    if ($number === null || !is_array($set['covers'] ?? null)) {
                        continue;
                    }
                    $covers = [];
                    foreach (array_slice(array_values($set['covers']), 0, count($ids)) as $cover) {
                        $book = is_array($cover) && is_int($cover['book'] ?? null) && $cover['book'] >= 1 && $cover['book'] <= count($ids) ? $cover['book'] : null;
                        if ($book === null) {
                            continue;
                        }
                        $verdict = $cover['review']['verdict'] ?? null;
                        $covers[] = [
                            'book' => $book,
                            'verdict' => in_array($verdict, ['ok', 'fix', 'unchecked'], true) ? $verdict : null,
                            'note' => $text($cover['review']['note'] ?? null, 400),
                            'history' => is_string($cover['history'] ?? null) ? $cover['history'] : null,
                            'preview' => null,
                        ];
                    }
                    if ($covers === []) {
                        continue;
                    }
                    $sets[] = ['number' => $number, 'from' => is_int($set['from'] ?? null) && in_array($set['from'], $numbers, true) ? $set['from'] : 0,
                        'label' => $text($set['label'] ?? null, 80), 'covers' => $covers];
                    $numbers[] = $number;
                }
                if ($sets !== []) {
                    $log[] = ['kind' => 'sets', 'sets' => $sets];
                }
            }
        }
        if ($log === [] || end($log)['kind'] !== 'user') {
            throw new HttpError(400, 'invalid_field', 'The conversation must end with a message.', ['field' => 'log']);
        }
        $log = $this->messageImages($log, $key);
        // The newest covers go as previews, each only from its own book's history; the older ones by their words only.
        $history = $this->history();
        $blobs = new BlobStore($this->app->pdo(), $this->app->libraryDir());
        $left = CoverDesign::MAX_SERIES_CHAT_PREVIEWS;
        for ($at = count($log) - 1; $at >= 0 && $left > 0; $at--) {
            if ($log[$at]['kind'] !== 'sets') {
                continue;
            }
            for ($set = count($log[$at]['sets']) - 1; $set >= 0 && $left > 0; $set--) {
                for ($one = count($log[$at]['sets'][$set]['covers']) - 1; $one >= 0 && $left > 0; $one--) {
                    $cover = $log[$at]['sets'][$set]['covers'][$one];
                    $left--;
                    $found = $cover['history'] === null ? null : $history->get($cover['history']);
                    if ($found !== null && $found['bookId'] === $ids[$cover['book'] - 1]) {
                        $log[$at]['sets'][$set]['covers'][$one]['preview'] = $blobs->readString($found['thumb'], $key, EpubArchive::ENTRY_BYTES);
                    }
                }
            }
        }
        return [$log, array_values(array_unique($numbers))];
    }

    /**
     * The plan of one set of a series' covers, made with the text model
     * before any of them is drawn; the page sends it with each cover of
     * the set, so they share their type, grid, palette and technique.
     */
    public function coverPlan(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        return Response::json($this->answer('ai/cover-plan', $request->json(), $session));
    }

    /** What coverPlan answers, also for a conversation's work on the server. */
    private function coverPlanAnswer(array $data, array $session): array
    {
        $books = $this->setBooks($data);
        $tags = CoverDesign::tags($data['tags'] ?? null);
        // The set's theme, which the AI chose from the books; an older page sends its own words.
        $direction = CoverDesign::theme($data['theme'] ?? null)['idea'] ?? Guard::string($data, 'style', 500);
        // A new set asked for in the conversation has no theme: the request is its direction.
        $changes = CoverDesign::changes($data['changes'] ?? null);
        $notes = is_string($data['notes'] ?? null) ? mb_substr($data['notes'], 0, CoverDesign::MAX_NOTES) : null;
        $key = Guard::libraryKey($this->app, $session);
        $references = $this->references($data['references'] ?? null, $key, $books[0]['draft']['seriesName'] ?? null);
        $cohesion = CoverDesign::cohesion($data['cohesion'] ?? null, $references !== [] ? CoverDesign::COHESION_UNIFORM : CoverDesign::COHESION_COLLECTION);
        $volumeNumbers = array_key_exists('volumeNumbers', $data) ? ($data['volumeNumbers'] === true) : ($references !== []);
        $pasted = $this->pasted($data['images'] ?? null, $key);
        $service = $this->service($key);
        $volumeStyle = CoverDesign::volumeStyle($data['volumeStyle'] ?? null);
        return (['plan' => $this->call(static fn (): array => $service->coverPlan($books, $direction, $tags, $notes, $references, $pasted, $changes, $cohesion, $volumeNumbers,
            $volumeStyle, CoverDesign::ratio($data['ratio'] ?? null)))]);
    }

    /**
     * The themes of the covers the page is about to draw at the same time,
     * chosen by the AI from the books and the person's choices, unlike the
     * ones drawn before: one per version of a book's cover, or one per set
     * of a series' covers.
     */
    public function coverThemes(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        return Response::json($this->answer('ai/cover-themes', $request->json(), $session));
    }

    /** What coverThemes answers, also for a conversation's work on the server. */
    private function coverThemesAnswer(array $data, array $session): array
    {
        $books = $this->setBooks($data);
        $count = is_int($data['count'] ?? null) ? max(1, min(CoverDesign::MAX_VERSIONS, $data['count'])) : 1;
        // The themes drawn before, with what each was about (an older page sends their names alone).
        $drawn = CoverDesign::drawnThemes($data['drawn'] ?? null);
        $tags = CoverDesign::tags($data['tags'] ?? null);
        $notes = is_string($data['notes'] ?? null) ? mb_substr($data['notes'], 0, CoverDesign::MAX_NOTES) : null;
        // Only whether covers of the library were chosen as the look: the themes need not see them.
        $references = is_array($data['references'] ?? null) && $data['references'] !== [];
        $sets = ($data['sets'] ?? false) === true;
        $cohesion = $sets ? CoverDesign::cohesion($data['cohesion'] ?? null) : null;
        $language = $this->uiLanguage($data);
        $key = Guard::libraryKey($this->app, $session);
        $pasted = $this->pasted($data['images'] ?? null, $key);
        $service = $this->service($key);
        return (['themes' => $this->call(static fn (): array => $service->coverThemes($books, $count, $sets, $tags, $notes, $references, $pasted,
            $drawn, $language, $cohesion, CoverDesign::ratio($data['ratio'] ?? null)))]);
    }

    /**
     * The books of a set as the page sends them, each with its research.
     *
     * @return list<array{id: string, draft: array, brief: ?string}>
     */
    private function setBooks(array $data): array
    {
        $books = [];
        foreach (is_array($data['books'] ?? null) ? array_slice(array_values($data['books']), 0, self::MAX_SET) : [] as $book) {
            if (!is_array($book)) {
                continue;
            }
            $books[] = [
                'id' => $this->requireBook($book['id'] ?? null),
                'draft' => $this->draft($book),
                'brief' => is_string($book['brief'] ?? null) ? mb_substr($book['brief'], 0, CoverDesign::MAX_BRIEF) : null,
            ];
        }
        if ($books === []) {
            throw new HttpError(400, 'invalid_field', 'books must list the set\'s books.', ['field' => 'books']);
        }
        return $books;
    }

    /** Addresses of covers the AI found on the web for this book, to download one by one. */
    public function findCovers(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $this->requireBook($data['id'] ?? null);
        $draft = $this->draft($data);
        $service = $this->service(Guard::libraryKey($this->app, $session));
        $found = $this->call(static fn (): array => $service->findCovers($draft));
        return Response::json(['found' => $found] + self::search($service));
    }

    /** Downloads one found cover and keeps it when it looks like a cover. */
    public function fetchCover(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $bookId = $this->requireBook($data['id'] ?? null);
        $url = Guard::string($data, 'imageUrl', 2048);
        $bytes = (new CoverDownload($this->app->aiImageFetch))->get($url);
        if ($bytes === null || !AiService::usableCover($bytes)) {
            return Response::json(['candidate' => null]);
        }
        $key = Guard::libraryKey($this->app, $session);
        $id = $this->candidates()->put($bookId, $bytes, $key->publicKey, ['kind' => 'found']);
        return Response::json(['candidate' => ['id' => $id, 'digest' => hash('sha256', $bytes)] + self::size($bytes)]);
    }

    /**
     * One new cover in one style; the browser asks once per option. With a
     * model (a cover kept for another book of the set, or another book's
     * cover as it is), the new cover is drawn as its sibling, so a whole
     * series gets one look.
     */
    public function generateCover(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        return Response::json($this->answer('ai/generate-cover', $request->json(), $session));
    }

    /** What generateCover answers, also for a conversation's work on the server. */
    private function generateCoverAnswer(array $data, array $session): array
    {
        $bookId = $this->requireBook($data['id'] ?? null);
        $draft = $this->draft($data);
        // The editable prompt is gone from the page; an older page may still send one.
        $prompt = is_string($data['prompt'] ?? null) ? trim(mb_substr($data['prompt'], 0, 8000)) : '';
        $brief = is_string($data['brief'] ?? null) ? mb_substr($data['brief'], 0, CoverDesign::MAX_BRIEF) : null;
        $tags = CoverDesign::tags($data['tags'] ?? null);
        $key = Guard::libraryKey($this->app, $session);
        $references = $this->references($data['references'] ?? null, $key, $draft['seriesName'] ?? null);
        // Asked to redraw the cover the book has: drawn from it, made better or in the style asked for. A book without one gets a new cover.
        $current = ($data['current'] ?? false) === true ? $this->currentCover($bookId, $key) : null;
        $scale = ImageSizes::scale($data['scale'] ?? null);
        // Each version the page asks for at once has its own theme, which the AI chose from the book; an older page sends its own words.
        $theme = CoverDesign::theme($data['theme'] ?? null);
        $style = $theme['idea'] ?? Guard::string($data, 'style', 500);
        $notes = is_string($data['notes'] ?? null) ? mb_substr($data['notes'], 0, CoverDesign::MAX_NOTES) : null;
        $plan = CoverDesign::plan($data['plan'] ?? null);
        $cohesion = CoverDesign::cohesion($data['cohesion'] ?? null, CoverDesign::COHESION_UNIFORM);
        // A set says whether its covers are numbered; a cover of one book is numbered only as the covers of its series the person chose
        // from the library are, when they show a number, and otherwise has none.
        $numbersAsReferences = !array_key_exists('volumeNumbers', $data) && $plan === null && self::numberedAsReferences($draft, $references);
        $volumeNumbers = array_key_exists('volumeNumbers', $data) ? ($data['volumeNumbers'] === true)
            : ($plan !== null ? CoverDesign::planHasVolumeNumbers($plan) : $numbersAsReferences);
        $volumeStyle = CoverDesign::volumeStyle($data['volumeStyle'] ?? null);
        $planLines = $plan === null ? [] : CoverDesign::planLines($plan, $bookId, $cohesion, $volumeNumbers);
        $themeLines = ($plan === null && CoverDesign::isRichTheme($theme)) ? CoverDesign::themeLines($theme, $references !== []) : [];
        // New covers are new: an earlier cover of the series is followed only when the person asks.
        $reference = ($data['followReference'] ?? false) === true ? $this->prompts()->referenceFor($bookId, $draft['seriesName']) : null;
        // Made better as it is, when nothing asks for another look: said by the set's first cover for the others, or found out here.
        $changes = CoverDesign::changes($data['changes'] ?? null);
        $pasted = $this->pasted($data['images'] ?? null, $key);
        $service = $this->service($key);
        $touchUp = $current !== null && (is_bool($data['touchUp'] ?? null) ? $data['touchUp']
            : $this->call(static fn (): bool => $service->keepsLook($tags, $references, $pasted, $notes, $changes)));
        $model = null;
        // Covers the person chose from the library are the look; a model of the set is then not needed, unless the covers are redrawn from the books' own.
        // Covers that share nothing are drawn each on its own.
        if (!$touchUp && ($references === [] || $current !== null) && is_array($data['model'] ?? null) && CoverDesign::followsFirst($cohesion)) {
            [$model, $modelReference] = $this->model($data['model'], $key);
            $reference = $modelReference ?? $reference;
        }
        $set = [];
        foreach (is_array($data['set'] ?? null) ? array_slice(array_values($data['set']), 0, self::MAX_SET) : [] as $title) {
            if (is_string($title) && trim($title) !== '') {
                $set[] = mb_substr(trim($title), 0, 300);
            }
        }
        $ratio = CoverDesign::ratio($data['ratio'] ?? null);
        $draw = static fn (?string $corrections = null): array => $service->generateCover($draft, $prompt, $style, $reference, $model, $set, $brief, $tags, $notes,
            $planLines, $references, $corrections, $changes, $pasted, $cohesion, $volumeNumbers, $ratio, $current, $scale, $touchUp, $numbersAsReferences, $themeLines, $volumeStyle);
        $cover = $this->call(static fn (): array => $draw());
        if (!AiService::usableCover($cover['bytes'], true)) {
            throw new HttpError(502, 'ai_request_failed', 'The image is not a usable cover.');
        }
        $review = null;
        // A cover only made better keeps what it had: nothing to look at.
        if (($data['review'] ?? false) === true && !$touchUp) {
            // The text model looks at the cover before the person does, beside the covers it must look like.
            $compare = [];
            foreach ($references as $chosen) {
                $number = $chosen['seriesIndex'] === null ? '' : ' (#' . rtrim(rtrim(sprintf('%.2F', (float) $chosen['seriesIndex']), '0'), '.') . ')';
                $compare[] = ['label' => $chosen['title'] . $number . ', a cover the reader chose from the library as the series\' look', 'bytes' => $chosen['bytes']];
            }
            if ($current !== null && $model !== null) {
                // Redrawn from the book's own cover: the set's first one redrawn is the style this one must share, not its layout.
                array_unshift($compare, ['label' => 'the first cover of this set, already redrawn in the new style this cover must share (not its composition or words)', 'bytes' => $model]);
            } elseif ($compare === [] && $model !== null) {
                $compare[] = ['label' => match (true) {
                    $cohesion === CoverDesign::COHESION_COLLECTION => 'the first cover of this collection, for typographic voice, medium and visual finish',
                    CoverDesign::sharesOne($cohesion) => 'the first cover of this set, for what the covers share only: ' . CoverDesign::shares($cohesion),
                    default => 'the first cover of this set, the model every other cover of the set follows',
                }, 'bytes' => $model];
            }
            // A cover redrawn from the book's own is checked against what the person asked of it, and keeps its own layout.
            $asked = $changes['change'] ?? ($notes !== null && trim($notes) !== '' ? trim($notes) : null);
            $cover = $service->reviewed($cover, $draw, $draft, $plan, $bookId, $compare, $this->uiLanguage($data), $asked,
                $current !== null ? CoverDesign::COHESION_COLLECTION : $cohesion, $volumeNumbers, $current === null ? $themeLines : []);
            $review = $cover['review'];
        }
        // Every cover drawn is kept in the book's cover history, used or not: the book's own only made better, with nothing asked of it, as improved.
        $enhanced = $touchUp && ($notes === null || trim($notes) === '') && $changes === null;
        $kept = $this->history()->keep($bookId, $enhanced ? 'enhanced' : 'generated', $cover['bytes'], $key->publicKey, $this->app->now(), Importer::timestamp($this->app->now()),
            array_filter(['theme' => ($theme['name'] ?? '') !== '' ? $theme['name'] : null, 'review' => $review, 'series' => $planLines !== [] || $references !== [] || $model !== null,
                'current' => $current !== null, 'scale' => $current !== null && $scale !== '1' ? $scale : null,
                'change' => $changes === null ? null : ($changes['label'] !== '' ? $changes['label'] : $changes['change'])],
                static fn (mixed $value): bool => $value !== null && $value !== false));
        $id = $this->candidates()->put($bookId, $cover['bytes'], $key->publicKey, [
            'kind' => 'generated', 'prompt' => $cover['prompt'], 'style' => $style, 'reference' => $reference, 'history' => $kept['id'] ?? null,
        ]);
        // A sibling the image model could not draw from the model image is drawn from words, and says so.
        // What was sent to the image model for it, word for word, which a conversation keeps with the cover.
        // A cover only made better says so, to the page and to the set's other covers.
        return (['candidate' => ['id' => $id, 'history' => $kept['id'] ?? null, 'fromModel' => $cover['fromModel'], 'review' => $review] + self::size($cover['bytes'])
            + ($touchUp ? ['touchUp' => true] : []),
            'sent' => $cover['sent'] ?? null] + ($current !== null ? ['touchUp' => $touchUp] : []));
    }

    /**
     * An image the person pasted or dropped as a reference for covers: kept
     * for a few hours in the AI's temporary folder, sealed with the
     * account's key like a drawn cover, and sent by its id with the covers,
     * plans and messages it goes with. The page makes it smaller first.
     */
    public function referenceImage(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $bytes = $request->binary();
        $size = $bytes === '' ? false : @getimagesizefromstring($bytes);
        if ($size === false || !in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $size[0] < 16 || $size[1] < 16) {
            throw new HttpError(422, 'unreadable_image');
        }
        $key = Guard::libraryKey($this->app, $session);
        $id = $this->candidates()->put(self::PASTED, $bytes, $key->publicKey, ['kind' => 'pasted']);
        return Response::json(['image' => ['id' => $id, 'width' => $size[0], 'height' => $size[1]]]);
    }

    /**
     * The images the person pasted as references that the request names,
     * at most CoverDesign::MAX_PASTED; one gone from the temporary folder
     * (after a few hours) is left out.
     *
     * @return list<string>
     */
    private function pasted(mixed $ids, LibraryKey $key): array
    {
        $images = [];
        foreach (is_array($ids) ? array_slice(array_values(array_unique(array_filter($ids, 'is_string'))), 0, CoverDesign::MAX_PASTED) : [] as $id) {
            $kept = $this->candidates()->get($id, self::PASTED, $key);
            if ($kept !== null && ($kept['meta']['kind'] ?? null) === 'pasted') {
                $images[] = $kept['bytes'];
            }
        }
        return $images;
    }

    /**
     * The covers in the library of the other books of these books' series,
     * then of the others by their authors, which the person can choose as
     * the look of the new ones: in the order of the series, without the
     * books being drawn.
     */
    public function seriesCovers(Request $request): Response
    {
        Guard::session($this->app, $request);
        return Response::json(['covers' => array_slice(array_values(array_filter(
            $this->related($request->json(), true),
            static fn (array $book): bool => $book['coverFull'] !== null,
        )), 0, self::MAX_RELATED)]);
    }

    /**
     * The books in the library of these books' series, then the others by
     * the same authors, which the person can choose as the style their
     * details keep; without the books being filled in.
     */
    public function seriesBooks(Request $request): Response
    {
        Guard::session($this->app, $request);
        return Response::json(['books' => array_slice($this->related($request->json(), true), 0, self::MAX_RELATED)]);
    }

    /**
     * The other books of the series of the books listed in ids (or named
     * seriesName), in its order; with $byAuthor, then the other books by
     * their authors (or those named in authors), by title.
     *
     * @return list<array{id: string, title: string, authors: list<string>, seriesName: ?string, seriesIndex: ?float, sameSeries: bool, cover: ?string, coverFull: ?string}>
     */
    private function related(array $data, bool $byAuthor): array
    {
        $ids = [];
        foreach (is_array($data['ids'] ?? null) ? array_slice(array_values($data['ids']), 0, self::MAX_SET) : [] as $id) {
            $ids[] = $this->requireBook($id);
        }
        $books = new Books($this->app->pdo());
        $names = [];
        $authors = [];
        $asked = array_map(static fn (string $id): array => $books->get($id)['metadata'] ?? [], $ids);
        foreach ([is_string($data['seriesName'] ?? null) ? $data['seriesName'] : null, ...array_map(static fn (array $metadata): ?string => $metadata['seriesName'] ?? null, $asked)] as $name) {
            $folded = self::seriesKey($name);
            if ($folded !== '') {
                $names[$folded] = true;
            }
        }
        $named = is_array($data['authors'] ?? null) ? ['authors' => array_slice(array_values(array_filter($data['authors'], 'is_string')), 0, 20)] : [];
        foreach ($byAuthor ? [...$asked, $named] : [] as $metadata) {
            foreach ($metadata['authors'] ?? [] as $author) {
                $folded = self::authorKey($author);
                if ($folded !== '') {
                    $authors[$folded] = true;
                }
            }
        }
        $found = [];
        foreach ($names === [] && $authors === [] ? [] : $books->shelf(true) as $entry) {
            $book = $entry['book'];
            $metadata = $entry['metadata'];
            if (in_array($book['id'], $ids, true)) {
                continue;
            }
            $sameSeries = isset($names[self::seriesKey($metadata['seriesName'])]);
            $sameAuthor = array_filter($metadata['authors'], static fn (string $author): bool => isset($authors[self::authorKey($author)])) !== [];
            if (!$sameSeries && !$sameAuthor) {
                continue;
            }
            $found[] = [
                'id' => $book['id'], 'title' => $metadata['title'], 'authors' => $metadata['authors'],
                'seriesName' => $metadata['seriesName'], 'seriesIndex' => $metadata['seriesIndex'], 'sameSeries' => $sameSeries,
                'cover' => $book['coverThumbPath'], 'coverFull' => $book['coverImagePath'],
            ];
        }
        usort($found, static fn (array $a, array $b): int => $b['sameSeries'] <=> $a['sameSeries']
            ?: ($a['sameSeries'] ? ($a['seriesIndex'] ?? PHP_FLOAT_MAX) <=> ($b['seriesIndex'] ?? PHP_FLOAT_MAX) : 0)
            ?: strnatcasecmp($a['title'], $b['title']));
        return $found;
    }

    /** An author's name as compared: its words without case or order ("Lovelace, Ada" is "Ada Lovelace"). */
    private static function authorKey(string $name): string
    {
        $words = array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($name)) ?: [], static fn (string $word): bool => mb_strlen($word) > 1);
        sort($words);
        return implode(' ', $words);
    }

    /**
     * The details of the books the person chose from the library as the
     * style to keep, without the books being filled in.
     *
     * @param list<string> $exclude
     * @return list<array>
     */
    private function styleReferences(mixed $ids, array $exclude): array
    {
        if (!is_array($ids)) {
            return [];
        }
        $books = new Books($this->app->pdo());
        $references = [];
        foreach (array_slice(array_values(array_unique(array_filter($ids, 'is_string'))), 0, self::MAX_STYLE_REFERENCES) as $id) {
            $book = $books->get($this->requireBook($id));
            if (in_array($id, $exclude, true) || $book === null || $book['book']['trashedAt'] !== null) {
                continue;
            }
            $references[] = Fields::sanitize($book['metadata']);
        }
        return $references;
    }

    /** A series' name as compared: without case or extra spaces. */
    private static function seriesKey(?string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $name)));
    }

    /**
     * The covers the person chose from the library as the series' look,
     * each fitted to the size the AI draws, in the order chosen.
     *
     * @return list<array{title: string, seriesIndex: ?float, bytes: string}>
     */
    private function references(mixed $ids, LibraryKey $key, ?string $series = null): array
    {
        if (!is_array($ids)) {
            return [];
        }
        $books = new Books($this->app->pdo());
        $blobs = new BlobStore($this->app->pdo(), $this->app->libraryDir());
        $references = [];
        foreach (array_slice(array_values(array_unique(array_filter($ids, 'is_string'))), 0, CoverDesign::MAX_REFERENCES) as $id) {
            $book = $books->get($this->requireBook($id));
            $blob = $book['book']['coverImagePath'] ?? null;
            if (!is_string($blob)) {
                continue;
            }
            $bytes = CoverImage::fitted($blobs->readString($blob, $key, EpubArchive::ENTRY_BYTES), 1024, 1536);
            if ($bytes !== null) {
                // A cover of another book by the author, not of this series, keeps its number to itself.
                $references[] = ['title' => (string) $book['metadata']['title'], 'seriesIndex' => $book['metadata']['seriesIndex'], 'bytes' => $bytes,
                    'sameSeries' => self::seriesKey($series) === '' || self::seriesKey($book['metadata']['seriesName']) === self::seriesKey($series)];
            }
        }
        return $references;
    }

    /**
     * Whether a cover of one book may carry its volume number: only when it
     * has a number in a series and the person chose covers of that series
     * from the library as its look, which it is then numbered like.
     *
     * @param list<array{sameSeries: bool}> $references
     */
    private static function numberedAsReferences(array $draft, array $references): bool
    {
        if (self::seriesKey($draft['seriesName'] ?? null) === '' || ($draft['seriesIndex'] ?? null) === null) {
            return false;
        }
        foreach ($references as $reference) {
            if ($reference['sameSeries']) {
                return true;
            }
        }
        return false;
    }

    /**
     * The image a series cover is drawn from, and the words it was drawn
     * with: a cover the AI drew for a book of the set. A cover already in
     * the library is never the model, so the covers drawn are new.
     *
     * @return array{0: string, 1: array{bookId: string, title: string, style: string, prompt: string}|null}
     */
    private function model(array $model, LibraryKey $key): array
    {
        $modelBook = $this->requireBook($model['book'] ?? null);
        $kept = is_string($model['candidate'] ?? null) ? $this->candidates()->get($model['candidate'], $modelBook, $key) : null;
        if ($kept === null) {
            // Gone from the temporary folder after a few hours: the cover is still in the book's history, without its words.
            $history = is_string($model['history'] ?? null) ? $this->history()->get($model['history']) : null;
            if ($history === null || $history['bookId'] !== $modelBook) {
                throw new HttpError(404, 'ai_cover_expired');
            }
            return [(new BlobStore($this->app->pdo(), $this->app->libraryDir()))->readString($history['cover'], $key, EpubArchive::ENTRY_BYTES), null];
        }
        $book = (new Books($this->app->pdo()))->get($modelBook);
        $meta = $kept['meta'];
        $words = is_string($meta['prompt'] ?? null)
            ? ['bookId' => $modelBook, 'title' => (string) ($book['metadata']['title'] ?? ''), 'style' => is_string($meta['style'] ?? null) ? $meta['style'] : '', 'prompt' => $meta['prompt']]
            : null;
        return [$kept['bytes'], $words];
    }

    /**
     * The resolutions the book's cover can be redrawn at (ImageSizes), with
     * the proportions chosen (ratio): its own, half as large again and twice
     * as large, and its size now.
     */
    public function enhanceSizes(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $bookId = $this->requireBook($data['id'] ?? null);
        $key = Guard::libraryKey($this->app, $session);
        $image = $this->coverOf($bookId, $key);
        $service = $this->service($key);
        return Response::json(['cover' => self::size($image), 'sizes' => $service->enhanceSizes($image, CoverDesign::ratio($data['ratio'] ?? null))]);
    }

    /** The book's cover as the library keeps it, to redraw it from; null when it has none, or one gd can't read. */
    private function currentCover(string $bookId, LibraryKey $key): ?string
    {
        $blob = (new Books($this->app->pdo()))->get($bookId)['book']['coverImagePath'] ?? null;
        if (!is_string($blob)) {
            return null;
        }
        $bytes = (new BlobStore($this->app->pdo(), $this->app->libraryDir()))->readString($blob, $key, EpubArchive::ENTRY_BYTES);
        return @getimagesizefromstring($bytes) === false ? null : $bytes;
    }

    /** The book's cover as the library keeps it. */
    private function coverOf(string $bookId, LibraryKey $key): string
    {
        $blob = (new Books($this->app->pdo()))->get($bookId)['book']['coverImagePath'] ?? null;
        if (!is_string($blob)) {
            throw new HttpError(404, 'not_found', 'The book has no cover to improve.');
        }
        return (new BlobStore($this->app->pdo(), $this->app->libraryDir()))->readString($blob, $key, EpubArchive::ENTRY_BYTES);
    }

    /** The series' visual reference the next generated covers follow, if any. */
    public function reference(Request $request): Response
    {
        Guard::session($this->app, $request);
        $data = $request->json();
        $bookId = $this->requireBook($data['id'] ?? null);
        $series = isset($data['seriesName']) && is_string($data['seriesName']) ? mb_substr($data['seriesName'], 0, 500) : null;
        $reference = $this->prompts()->referenceFor($bookId, $series);
        return Response::json(['reference' => $reference === null ? null : ['bookId' => $reference['bookId'], 'title' => $reference['title']]]);
    }

    /** A kept cover, to show among the options. */
    public function candidate(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $bookId = $this->requireBook($request->query['book'] ?? null);
        $kept = $this->candidates()->get((string) ($request->query['id'] ?? ''), $bookId, Guard::libraryKey($this->app, $session));
        $size = $kept === null ? false : @getimagesizefromstring($kept['bytes']);
        if ($kept === null || $size === false) {
            throw new HttpError(404, 'not_found');
        }
        $response = new Response(200, $kept['bytes'], image_type_to_mime_type($size[2]));
        $response->headers['Cache-Control'] = 'private, max-age=3600';
        return $response;
    }

    /**
     * Makes a kept cover the book's cover. A generated one is remembered as
     * the series' visual reference, and travels to the app with the library.
     */
    public function useCover(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $bookId = $this->requireBook($data['id'] ?? null);
        $key = Guard::libraryKey($this->app, $session);
        $kept = $this->candidates()->get(Guard::string($data, 'candidate', 64), $bookId, $key);
        if ($kept === null) {
            // Gone from the temporary folder after a few hours: a cover the AI drew is still in the book's history.
            $history = is_string($data['history'] ?? null) ? $this->history()->get($data['history']) : null;
            if ($history === null || $history['bookId'] !== $bookId) {
                throw new HttpError(404, 'ai_cover_expired');
            }
            $book = LibraryController::editorFor($this->app)->useHistoryCover($bookId, $history['id']);
            return Response::json(['book' => LibraryController::detail($book, new Books($this->app->pdo()))]);
        }
        $meta = $kept['meta'];
        $editor = LibraryController::editorFor($this->app);
        // A cover the AI drew or improved is in the history already; a cover found on the web joins it when used.
        $history = is_string($meta['history'] ?? null) ? $this->history()->get($meta['history']) : null;
        $book = $history !== null && $history['bookId'] === $bookId
            ? $editor->useHistoryCover($bookId, $history['id'])
            : $editor->replaceCover($bookId, $kept['bytes'], $key, match ($meta['kind'] ?? null) {
                'generated' => 'generated',
                'enhanced' => 'enhanced',
                default => 'found',
            });
        if (($meta['kind'] ?? null) === 'generated' && is_string($meta['prompt'] ?? null) && is_string($meta['style'] ?? null)) {
            $metadata = $book['metadata'];
            $this->prompts()->add(
                ['bookId' => $bookId, 'prompt' => $meta['prompt'], 'style' => $meta['style'], 'reference' => is_array($meta['reference'] ?? null) ? $meta['reference'] : null],
                (string) $metadata['title'],
                $metadata['seriesName'] ?? null,
                isset($metadata['seriesIndex']) ? (float) $metadata['seriesIndex'] : null,
                $this->app->nowMillis(),
            );
        }
        return Response::json(['book' => LibraryController::detail($book, new Books($this->app->pdo()))]);
    }

    private function saved(): Response
    {
        return Response::json(['ai' => $this->settings()->status()]);
    }

    /**
     * The AI with the models of one use (AiSettings::USES), as chosen in
     * Settings or the newest the keys list: its provider's text model and
     * effort (Claude's or Gemini's when chosen for it), and the image model
     * of the provider that draws the covers (OpenAI's or Gemini's).
     */
    private function service(LibraryKey $key, string $use = 'covers'): AiService
    {
        $settings = $this->settings();
        $usage = $settings->forUse($use);
        $chosen = $settings->models();
        $openAiKey = $settings->apiKey($key, 'openai');
        $anthropicKey = $usage['provider'] === 'anthropic' ? $settings->apiKey($key, 'anthropic') : null;
        $drawsWithGemini = $use === 'covers' && $settings->imageProvider() === 'gemini';
        $googleKey = $usage['provider'] === 'gemini' || $drawsWithGemini ? $settings->apiKey($key, 'gemini') : null;
        if ($openAiKey === null && $anthropicKey === null && $googleKey === null) {
            throw new HttpError(409, $settings->hasKey('anthropic') || $settings->hasKey('gemini') ? 'ai_openai_needed' : 'ai_not_configured');
        }
        $this->requireCurl();
        $writer = null;
        if ($anthropicKey !== null) {
            $list = $usage['model'] === null ? $this->claudeModels($anthropicKey, false) : ($settings->claudeModelList(PHP_INT_MAX, 0) ?? []);
            $model = $usage['model'] ?? ClaudeModels::newest($list) ?? Claude::FALLBACK_MODEL;
            $listed = array_values(array_filter($list, static fn (array $choice): bool => $choice['id'] === $model))[0] ?? null;
            $writer = new Claude($anthropicKey, $this->app->openAiPost, $model, ($listed['reasoning'] ?? true) ? $usage['effort'] : null, $listed['adaptive'] ?? true);
        }
        $gemini = null;
        if ($googleKey !== null) {
            $writes = $usage['provider'] === 'gemini';
            $list = ($writes && $usage['model'] === null) || ($drawsWithGemini && $chosen['geminiImageModel'] === null)
                ? $this->geminiModels($googleKey, false) : ($settings->geminiModelList(PHP_INT_MAX, 0) ?? ['text' => [], 'image' => []]);
            $model = ($writes ? $usage['model'] : null) ?? GeminiModels::newest($list['text']) ?? Gemini::FALLBACK_MODEL;
            $listed = array_values(array_filter($list['text'], static fn (array $choice): bool => $choice['id'] === $model))[0] ?? null;
            // The newest may be only on paid plans: when it was not chosen, the next ones write when the key's plan can't use it.
            $stepDown = $writes && $usage['model'] === null ? GeminiModels::stepDown($list['text'], $model) : [];
            $gemini = new Gemini($googleKey, $this->app->openAiPost, $model, ($listed['reasoning'] ?? true) ? $usage['effort'] : null,
                $chosen['geminiImageModel'] ?? GeminiModels::newestImage($list['image']) ?? Gemini::FALLBACK_IMAGE, $chosen['imageQuality'], $stepDown);
            if ($writes) {
                $writer = $gemini;
            }
        }
        $openAi = null;
        if ($openAiKey !== null) {
            $text = $usage['provider'] === 'openai' ? $usage['model'] : AiModels::FALLBACK_TEXT;
            $image = $chosen['imageModel'];
            if ($text === null || $image === null) {
                $list = $this->modelList($openAiKey, false);
                $text ??= AiModels::newest($list['text'] ?? []) ?? AiModels::FALLBACK_TEXT;
                $image ??= AiModels::newest($list['image'] ?? []) ?? AiModels::FALLBACK_IMAGE;
            }
            $openAi = new OpenAi($openAiKey, $this->app->openAiPost, $text, $usage['effort'], $image, $chosen['imageQuality']);
        }
        return $this->lastService = new AiService($openAi, $writer, $drawsWithGemini ? $gemini : $openAi);
    }

    /** The OpenAI key, for what only OpenAI does: the voice's samples. */
    private function apiKey(LibraryKey $key): string
    {
        $apiKey = $this->settings()->apiKey($key);
        if ($apiKey === null) {
            throw new HttpError(409, $this->settings()->hasKey('anthropic') || $this->settings()->hasKey('gemini') ? 'ai_openai_needed' : 'ai_not_configured');
        }
        $this->requireCurl();
        return $apiKey;
    }

    private function requireCurl(): void
    {
        if ($this->app->openAiPost === null && !extension_loaded('curl')) {
            throw new HttpError(503, 'ai_needs_curl', 'The AI features need PHP\'s curl extension.');
        }
    }

    /**
     * The Anthropic key's models: listed again when $fresh or older than a
     * day. When the list can't be had, the last one, or an empty one, and
     * Claude falls back to the model Foliore knows.
     *
     * @return list<array{id: string, reasoning: bool, adaptive: bool}>
     * @throws AiFailure when $fresh
     */
    private function claudeModels(string $apiKey, bool $fresh): array
    {
        $settings = $this->settings();
        $now = $this->app->nowMillis();
        if (!$fresh && ($cached = $settings->claudeModelList(self::MODEL_LIST_AGE, $now)) !== null) {
            return $cached;
        }
        try {
            $choices = ClaudeModels::choices((new Claude($apiKey, $this->app->openAiPost))->models());
        } catch (AiFailure $failure) {
            if ($fresh) {
                throw $failure;
            }
            error_log('[Foliore] Claude models could not be listed: ' . $failure->reason);
            return $settings->claudeModelList(PHP_INT_MAX, $now) ?? [];
        }
        if ($choices !== []) {
            $settings->saveClaudeModelList($choices, $now);
        }
        return $choices;
    }

    /**
     * The Google key's models: listed again when $fresh or older than a
     * day. When the list can't be had, the last one, or empty lists, and
     * Gemini falls back to the models Foliore knows.
     *
     * @return array{text: list<array{id: string, reasoning: bool}>, image: list<array{id: string}>, voice: list<array{id: string}>}
     * @throws AiFailure when $fresh
     */
    private function geminiModels(string $apiKey, bool $fresh): array
    {
        $settings = $this->settings();
        $now = $this->app->nowMillis();
        if (!$fresh && ($cached = $settings->geminiModelList(self::MODEL_LIST_AGE, $now)) !== null) {
            return $cached;
        }
        try {
            $choices = GeminiModels::choices((new Gemini($apiKey, $this->app->openAiPost))->models());
        } catch (AiFailure $failure) {
            if ($fresh) {
                throw $failure;
            }
            error_log('[Foliore] Gemini models could not be listed: ' . $failure->reason);
            return $settings->geminiModelList(PHP_INT_MAX, $now) ?? ['text' => [], 'image' => [], 'voice' => []];
        }
        if ($choices['text'] !== [] || $choices['image'] !== []) {
            $settings->saveGeminiModelList($choices, $now);
        }
        return $choices;
    }

    /**
     * The key's models: listed again when $fresh or older than a day. When
     * the list can't be had (a key restricted to some endpoints), the last
     * one, or null, and the AI falls back to the models Foliore knows.
     *
     * @return array{text: list<array{id: string, reasoning: bool}>, image: list<array{id: string}>, voice: list<array{id: string}>}|null
     * @throws AiFailure when $fresh
     */
    private function modelList(string $apiKey, bool $fresh): ?array
    {
        $settings = $this->settings();
        $now = $this->app->nowMillis();
        if (!$fresh && ($cached = $settings->modelList(self::MODEL_LIST_AGE, $now)) !== null) {
            return $cached;
        }
        try {
            $choices = AiModels::choices((new OpenAi($apiKey, $this->app->openAiPost))->models());
        } catch (AiFailure $failure) {
            if ($fresh) {
                throw $failure;
            }
            error_log('[Foliore] AI models could not be listed: ' . $failure->reason);
            return $settings->modelList(PHP_INT_MAX, $now);
        }
        if ($choices['text'] !== [] || $choices['image'] !== []) {
            $settings->saveModelList($choices, $now);
        }
        return $choices;
    }

    /**
     * A passage from the middle of the book, for the AI to write the About
     * text in the author's voice; null when the book can't be read or has
     * too little text. The decrypted copy lives only during the request.
     */
    private function sample(?array $book, LibraryKey $key): ?string
    {
        $blob = $book['book']['originalFilePath'] ?? null;
        if (!is_string($blob)) {
            return null;
        }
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
            error_log('[Foliore] No text sample for the AI: ' . $error->getMessage());
            return null;
        } finally {
            $temp->cleanUp();
        }
    }

    /**
     * Runs one call to OpenAI and turns its failure into an answer the page
     * explains (AiErrorCodes in the app), with OpenAI's own words as detail.
     *
     * @template T
     * @param \Closure(): T $call
     * @return T
     */
    private function call(\Closure $call): mixed
    {
        try {
            return $call();
        } catch (AiFailure $failure) {
            // Stopped by the page, which no longer waits for the answer.
            if ($failure->reason === 'stopped') {
                throw new HttpError(409, 'request_stopped', 'The request was stopped.');
            }
            error_log('[Foliore] AI request failed: ' . $failure->reason);
            [$status, $code] = match ($failure->reason) {
                'rate_limited' => [429, 'ai_rate_limited'],
                'key_rejected' => [400, 'ai_key_rejected'],
                'quota' => [402, 'ai_quota'],
                'anthropic_key_rejected' => [400, 'ai_anthropic_key_rejected'],
                'anthropic_quota' => [402, 'ai_anthropic_quota'],
                'gemini_key_rejected' => [400, 'ai_gemini_key_rejected'],
                'gemini_quota' => [402, 'ai_gemini_quota'],
                'openai_needed' => [409, 'ai_openai_needed'],
                default => [502, 'ai_request_failed'],
            };
            throw new HttpError($status, $code, $failure->detail ?? $code, $failure->detail === null ? [] : ['detail' => $failure->detail]);
        }
    }

    /**
     * The language for tags and the About text: null for each book's own, or
     * the language the page is shown in when the person chose Foliore's.
     */
    private function textLanguage(array $data): ?string
    {
        return $this->settings()->textLanguage() === 'app' ? $this->uiLanguage($data) : null;
    }

    /** The language the page is shown in, for what the AI writes to the person. */
    private function uiLanguage(array $data): string
    {
        $shown = is_string($data['uiLanguage'] ?? null) ? Languages::code(mb_substr($data['uiLanguage'], 0, 32)) : null;
        return $shown ?? 'en';
    }

    private function draft(array $data): array
    {
        if (!is_array($data['metadata'] ?? null)) {
            throw new HttpError(400, 'invalid_field', 'metadata must be an object.', ['field' => 'metadata']);
        }
        $draft = Fields::sanitize($data['metadata']);
        if ($draft['title'] === '') {
            throw new HttpError(400, 'title_required');
        }
        return $draft;
    }

    /** The metadata prompt, with the person's notes, which come first. */
    private function prompt(array $data): string
    {
        $prompt = trim(Guard::string($data, 'prompt', 8000));
        if ($prompt === '') {
            throw new HttpError(400, 'invalid_field', 'The prompt is empty.', ['field' => 'prompt']);
        }
        $notes = trim(Guard::string($data, 'notes', 4 * CoverDesign::MAX_NOTES));
        return $notes === '' ? $prompt : $prompt . "\n\nNotes from the reader, which come first: " . mb_substr($notes, 0, CoverDesign::MAX_NOTES);
    }

    private function requireBook(mixed $id): string
    {
        if (!is_string($id) || preg_match('/^[A-Za-z0-9._-]{1,64}$/', $id) !== 1 || (new Books($this->app->pdo()))->get($id) === null) {
            throw new HttpError(404, 'book_not_found');
        }
        return $id;
    }

    /** @return array{width: int, height: int} */
    private static function size(string $bytes): array
    {
        $size = @getimagesizefromstring($bytes);
        return ['width' => $size === false ? 0 : (int) $size[0], 'height' => $size === false ? 0 : (int) $size[1]];
    }

    private function settings(): AiSettings
    {
        return new AiSettings($this->app->settings());
    }

    private function prompts(): CoverPrompts
    {
        return new CoverPrompts($this->app->settings());
    }

    private function history(): CoverHistory
    {
        $pdo = $this->app->pdo();
        return new CoverHistory($pdo, new BlobStore($pdo, $this->app->libraryDir()));
    }

    private function candidates(): Candidates
    {
        return new Candidates($this->app->libraryDir());
    }
}

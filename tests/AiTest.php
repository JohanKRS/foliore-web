<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Ai\AboutHtml;
use Foliore\Ai\Conversations;
use Foliore\Ai\Work\Work;
use Foliore\Api\Guard;
use Foliore\Http\Request;
use Foliore\Ai\AiModels;
use Foliore\Ai\AiService;
use Foliore\Ai\Claude;
use Foliore\Ai\Gemini;
use Foliore\Ai\CoverDownload;
use Foliore\Ai\CoverDesign;
use Foliore\Ai\CoverPrompts;
use Foliore\Ai\ImageSizes;
use Foliore\Ai\MetadataStandard;
use Foliore\Ai\OpenAi;
use Foliore\Library\Books;
use Foliore\App;
use Foliore\Background\Heartbeat;
use Foliore\Background\Jobs;
use Foliore\Background\Spawn;
use Foliore\Security\Sessions;
use Foliore\Storage\Database;
use Foliore\Storage\Settings;

/**
 * The AI features with an OpenAI API key, against a fake OpenAI: the key is
 * sealed, requests carry the app's instructions, answers become a preview or
 * covers, failures are explained, found covers are checked before use, and a
 * generated cover becomes the series' visual reference.
 */
final class AiTest extends TestCase
{
    private int $now = 1_800_000_000;
    private string $root = '';
    /** @var list<array{url: string, apiKey: string, body: array}> */
    private array $sent = [];
    /** @var list<array{status: int, body: string}> */
    private array $answers = [];
    /** What the Models API lists for the key, or an error status. */
    private array|int $listed = [];
    private int $listings = 0;
    /** What Anthropic's Models API lists for the key, or an error status. */
    private array|int $claudeListed = [];
    /** What Google's Models API lists for the key (v1 and v1beta alike). */
    private array $geminiListed = [];

    public function testKeyIsSealedAndRequired(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $call = fn (string $method, string $route, ?array $body = null) => $this->request($app, $method, $route, $body, $cookies, $method === 'POST' ? $csrf : []);

        $this->assertSame(['hasApiKey' => false, 'textLanguage' => 'book'], array_intersect_key(self::body($call('GET', 'ai'))['ai'], ['hasApiKey' => 1, 'textLanguage' => 1]));
        $this->assertSame('ai_not_configured', self::errorCode($call('POST', 'ai/metadata', ['id' => $bookId, 'metadata' => ['title' => 'Book'], 'prompt' => 'Fill.'])));
        $this->assertSame('invalid_api_key', self::errorCode($call('POST', 'ai/key', ['apiKey' => 'with spaces in it'])));
        $saved = self::body($call('POST', 'ai/key', ['apiKey' => '  sk-proj-secret-0123456789  ']));
        $this->assertSame(['hasApiKey' => true, 'textLanguage' => 'book'], array_intersect_key($saved['ai'], ['hasApiKey' => 1, 'textLanguage' => 1]));
        $this->assertSame(['ai'], array_keys($saved));
        $stored = (string) (new Settings(Database::open($app->config()->databasePath())))->get('ai.openai.apiKey');
        $this->assertFalse(str_contains($stored, 'sk-proj'), 'the key is sealed');

        $this->answers[] = ['status' => 200, 'body' => self::answer(['title' => 'Book', 'subtitle' => null, 'authors' => [], 'sortAuthor' => null,
            'language' => null, 'publisher' => null, 'publishedDate' => null, 'description' => null, 'tags' => [], 'isbn' => null,
            'seriesName' => null, 'seriesIndex' => null])];
        $this->assertSame(200, $call('POST', 'ai/metadata', ['id' => $bookId, 'metadata' => ['title' => 'Book'], 'prompt' => 'Fill.'])->status);
        $this->assertSame('sk-proj-secret-0123456789', $this->sent[0]['apiKey']);

        $this->assertSame(['hasApiKey' => false, 'textLanguage' => 'book'], array_intersect_key(self::body($call('POST', 'ai/key-clear', []))['ai'], ['hasApiKey' => 1, 'textLanguage' => 1]));
        $this->assertSame('ai_not_configured', self::errorCode($call('POST', 'ai/metadata', ['id' => $bookId, 'metadata' => ['title' => 'Book'], 'prompt' => 'Fill.'])));
    }

    public function testMetadataPreviewFollowsTheApp(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $draft = ['title' => 'Dom Casmurro', 'authors' => ['Machado de Assis'], 'language' => 'pt-BR', 'isbn' => null,
            'identifiers' => ['uuid' => 'abc', 'isbn' => 'ISBN 978-85-359-0277-8'], 'description' => 'Bentinho.'];
        $this->answers[] = ['status' => 200, 'body' => self::answer([
            'title' => 'Dom Casmurro', 'subtitle' => null, 'authors' => [' Machado de Assis '], 'sortAuthor' => 'Assis, Machado de',
            'language' => 'pt', 'publisher' => 'Penguin-Companhia', 'publishedDate' => 'Published in 1899, Rio', 'description' => 'Um romance.',
            'tags' => ['Romance', 'romance', 'Clássicos'], 'isbn' => null, 'seriesName' => null, 'seriesIndex' => null,
        ], true)];
        $preview = self::body($call('POST', 'ai/metadata', ['id' => $bookId, 'metadata' => $draft, 'prompt' => 'Fill in the details.']))['preview'];
        $this->assertSame('1899', $preview['publishedDate']);
        $this->assertSame(['Romance', 'Clássicos'], $preview['tags']);
        $this->assertSame(['Machado de Assis'], $preview['authors']);
        $this->assertSame('9788535902778', $preview['isbn'], 'an ISBN from the identifiers');
        $this->assertSame('pt', $preview['language']);

        $request = $this->sent[0];
        $this->assertSame('https://api.openai.com/v1/responses', $request['url']);
        // The newest flagship the key lists, with a medium effort unless Settings say otherwise.
        $this->assertSame('gpt-6', $request['body']['model']);
        $this->assertSame(['effort' => 'medium'], $request['body']['reasoning']);
        $this->assertSame([['type' => 'web_search']], $request['body']['tools']);
        $this->assertSame('json_schema', $request['body']['text']['format']['type']);
        $this->assertSame('foliore_metadata', $request['body']['text']['format']['name']);
        $text = $request['body']['input'][0]['content'][0]['text'];
        $this->assertTrue(str_starts_with($text, "Fill in the details.\n\nCurrent EPUB metadata:\nTitle: Dom Casmurro\n"));
        // Every field is rewritten to one standard: Thema tags, BCP 47 languages, the book's own language by default.
        $instructions = $request['body']['instructions'];
        $this->assertTrue(str_contains($instructions, 'Rewrite every field to this standard, also the ones that already have a value'));
        $this->assertTrue(str_contains($instructions, 'Tags follow the Thema subject categories'));
        $this->assertTrue(str_contains($instructions, "Write description/about and tags in the book's own language"));
        $this->assertFalse(str_contains($instructions, 'preserve the current value or return null'));
        $this->assertTrue(str_contains($text, "ISBN candidates from identifiers: 9788535902778\n"));

        // Failures are explained, with OpenAI's own words when there are no better ones.
        $failures = [
            [429, '{"error":{"code":"insufficient_quota","message":"You exceeded your current quota."}}', 'ai_quota'],
            [429, '{"error":{"code":"rate_limit_exceeded","message":"Slow down."}}', 'ai_rate_limited'],
            [401, '{"error":{"code":"invalid_api_key","message":"Incorrect API key provided."}}', 'ai_key_rejected'],
            [400, '{"error":{"message":"Unsupported parameter: reasoning.effort."}}', 'ai_request_failed'],
        ];
        foreach ($failures as [$status, $body, $code]) {
            $this->answers[] = ['status' => $status, 'body' => $body];
            $response = $call('POST', 'ai/metadata', ['id' => $bookId, 'metadata' => $draft, 'prompt' => 'Fill.']);
            $this->assertSame($code, self::errorCode($response));
        }
        $this->assertSame('Unsupported parameter: reasoning.effort.', self::body($response)['error']['detail']);
    }

    public function testTheConversationBesideAPreviewChangesWhatIsAsked(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $draft = ['title' => 'O Mapa', 'authors' => ['Ada Lovelace'], 'language' => 'pt-BR', 'seriesName' => 'Saga', 'seriesIndex' => 4];
        $fields = ['title' => 'O Último Mapa', 'subtitle' => null, 'authors' => ['Ada Lovelace'], 'sortAuthor' => 'Lovelace, Ada', 'language' => 'pt-BR',
            'publisher' => 'Editora Exemplo', 'publishedDate' => '2022', 'description' => '<p>Um mapa que aponta para onde o mar termina, e a tripulação.</p>',
            'tags' => ['Fantasia'], 'isbn' => null, 'seriesName' => 'A Saga dos Mapas', 'seriesIndex' => 4];

        // The preview comes with a word for the person, in the page's language, which the conversation starts with.
        $this->answers[] = ['status' => 200, 'body' => self::answer($fields + ['note' => 'Preenchi pela ficha da editora; não achei o ISBN.'])];
        $first = self::body($call('POST', 'ai/metadata', ['id' => $bookId, 'metadata' => $draft, 'prompt' => 'Fill in the details.', 'uiLanguage' => 'pt-BR']));
        $this->assertSame('Preenchi pela ficha da editora; não achei o ISBN.', $first['note']);
        $this->assertFalse(isset($first['preview']['note']));
        $this->assertTrue(in_array('note', $this->sent[0]['body']['text']['format']['schema']['required'], true));
        $this->assertTrue(str_contains($this->sent[0]['body']['instructions'], 'note is for the reader, in this language: pt-BR.'));

        // A change comes back as the whole preview again, with the reply.
        $changed = ['seriesIndex' => 5, 'description' => '<p>Um mapa que aponta para onde o mar termina.</p>'] + $fields;
        $this->answers[] = ['status' => 200, 'body' => self::answer(['reply' => 'Corrigi o número e encurtei a descrição.', 'preview' => $changed])];
        $log = [['kind' => 'preview', 'preview' => $first['preview'], 'note' => $first['note']], ['kind' => 'user', 'text' => 'É o volume 5. E a descrição sem a tripulação.']];
        $ask = static fn (array $log): array => ['id' => $bookId, 'metadata' => $draft, 'prompt' => 'Fill in the details.', 'uiLanguage' => 'pt-BR', 'log' => $log];
        $answer = self::body($call('POST', 'ai/metadata-chat', $ask($log)))['answer'];
        $this->assertSame('Corrigi o número e encurtei a descrição.', $answer['reply']);
        $this->assertSame([5, '<p>Um mapa que aponta para onde o mar termina.</p>', 'O Último Mapa'],
            [$answer['preview']['seriesIndex'], $answer['preview']['description'], $answer['preview']['title']]);
        $request = $this->sent[1]['body'];
        $this->assertSame('foliore_metadata_chat', $request['text']['format']['name']);
        $this->assertSame('foliore_metadata_chat', $request['prompt_cache_key']);
        $this->assertTrue(str_contains($request['instructions'], MetadataStandard::ABOUT_INSTRUCTIONS));
        $this->assertTrue(str_contains($request['instructions'], 'Rewrite every field to this standard'), 'the same standard');
        $this->assertTrue(str_contains($request['instructions'], 'return in preview every field as it should now be'));
        $this->assertTrue(str_starts_with($request['input'][0]['content'][0]['text'], "Fill in the details.\n\nCurrent EPUB metadata:\nTitle: O Mapa\n"));
        $this->assertTrue(str_ends_with($request['input'][0]['content'][0]['text'], "The reader's language: pt-BR.\n"));
        $this->assertSame('assistant', $request['input'][1]['role']);
        $this->assertSame(['reply' => 'Preenchi pela ficha da editora; não achei o ISBN.', 'preview' => ['title' => 'O Último Mapa', 'subtitle' => null,
            'authors' => ['Ada Lovelace'], 'sortAuthor' => 'Lovelace, Ada', 'language' => 'pt-BR', 'publisher' => 'Editora Exemplo', 'publishedDate' => '2022',
            'description' => '<p>Um mapa que aponta para onde o mar termina, e a tripulação.</p>', 'tags' => ['Fantasia'], 'isbn' => null,
            'seriesName' => 'A Saga dos Mapas', 'seriesIndex' => 4]], json_decode($request['input'][1]['content'], true));
        $this->assertSame(['role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'É o volume 5. E a descrição sem a tripulação.']]], $request['input'][2]);

        // A question gets an answer alone; what was said before goes first, unchanged, for the cache.
        $this->answers[] = ['status' => 200, 'body' => self::answer(['reply' => 'É como a editora escreve.', 'preview' => null])];
        $next = [...$log, ['kind' => 'assistant', 'text' => $answer['reply'], 'preview' => $answer['preview']], ['kind' => 'user', 'text' => 'Por que "A Saga"?']];
        $this->assertSame(['reply' => 'É como a editora escreve.', 'preview' => null], self::body($call('POST', 'ai/metadata-chat', $ask($next)))['answer']);
        $this->assertSame($request['input'], array_slice($this->sent[2]['body']['input'], 0, 3));
        $this->assertSame('Corrigi o número e encurtei a descrição.', json_decode($this->sent[2]['body']['input'][3]['content'], true)['reply']);

        // A new preview from the start, in the middle of the conversation, says so.
        $this->answers[] = ['status' => 200, 'body' => self::answer(['reply' => 'Ok.', 'preview' => null])];
        self::body($call('POST', 'ai/metadata-chat', $ask([...$next, ['kind' => 'preview', 'preview' => $changed, 'note' => ''], ['kind' => 'user', 'text' => 'E agora?']])));
        $this->assertSame('The reader asked for a new preview from the start.', $this->sent[3]['body']['input'][5]['content'][0]['text']);
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/metadata-chat', $ask(array_slice($next, 0, 3)))));
    }

    public function testTheConversationInTheReaderLooksInTheBookThroughTheBrowser(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $message = ['text' => 'O que ele quer dizer com isso?', 'quote' => "Olhos de  ressaca?\n Vá, de ressaca.", 'quoteSection' => 3,
            'at' => ['section' => 3, 'title' => 'XXXII — Olhos de ressaca', 'percent' => 21], 'wholeBook' => false];

        // The model asks to search the book: the call goes to the browser, with the items the conversation keeps.
        $this->answers[] = ['status' => 200, 'body' => (string) json_encode(['output' => [
            ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [], 'encrypted_content' => 'secret-1'],
            ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'search_book', 'arguments' => '{"query":"olhos","section":null}'],
        ]])];
        $first = self::body($call('POST', 'ai/book-chat', ['id' => $bookId, 'sections' => 5, 'items' => [], 'message' => $message]))['answer'];
        $this->assertSame([['callId' => 'call_1', 'name' => 'search_book', 'arguments' => ['query' => 'olhos', 'section' => null]]], $first['calls']);
        $this->assertSame(null, $first['reply']);
        $said = "[Reading section 3, \"XXXII — Olhos de ressaca\", 21% into the book. Look only up to where I have read.]\n"
            . "[The passage I selected, in section 3: \"Olhos de ressaca? Vá, de ressaca.\"]\n\nO que ele quer dizer com isso?";
        $this->assertSame([['role' => 'user', 'content' => $said], ['type' => 'reasoning', 'summary' => [], 'encrypted_content' => 'secret-1'],
            ['type' => 'function_call', 'call_id' => 'call_1', 'name' => 'search_book', 'arguments' => '{"query":"olhos","section":null}']], $first['items']);
        $request = $this->sent[0]['body'];
        $this->assertFalse($request['store']);
        $this->assertSame('auto', $request['tool_choice']);
        $this->assertSame(['reasoning.encrypted_content'], $request['include']);
        $this->assertSame(['search_book', 'read_section', 'table_of_contents'], array_column($request['tools'], 'name'));
        $this->assertSame('foliore_book_chat', $request['text']['format']['name']);
        $this->assertSame(1, preg_match('/^foliore_book_chat_[0-9a-f]{16}$/', $request['prompt_cache_key']));
        $this->assertTrue(str_contains($request['instructions'], 'not even from your own knowledge of it'), 'no spoilers');
        $this->assertTrue(str_contains($request['input'][0]['content'][0]['text'], 'It has 5 sections, numbered from 1'));
        $this->assertSame(['role' => 'user', 'content' => [['type' => 'input_text', 'text' => $said]]], $request['input'][1]);

        // The browser sends what it found; the answer points to passages. What was sent before goes first, unchanged, for the cache.
        $this->answers[] = ['status' => 200, 'body' => self::answer(['reply' => 'Ressaca é o mar agitado.', 'passages' => [
            ['section' => 2, 'quote' => ' olhos de cigana oblíqua e dissimulada ', 'label' => 'Capítulo XXV'], ['section' => 2, 'quote' => ' ', 'label' => 'x']]])];
        $second = self::body($call('POST', 'ai/book-chat', ['id' => $bookId, 'sections' => 5, 'items' => $first['items'],
            'outputs' => [['callId' => 'call_1', 'output' => '{"matches":9}']]]))['answer'];
        $this->assertSame('Ressaca é o mar agitado.', $second['reply']);
        $this->assertSame([['section' => 2, 'quote' => 'olhos de cigana oblíqua e dissimulada', 'label' => 'Capítulo XXV']], $second['passages']);
        $this->assertSame([], $second['calls']);
        $next = $this->sent[1]['body'];
        $this->assertSame([...$request['input'], ...array_slice($first['items'], 1)], array_slice($next['input'], 0, 4));
        $this->assertSame(['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => '{"matches":9}'], $next['input'][4]);
        $this->assertSame(['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => '{"matches":9}'], $second['items'][0]);
        $this->assertSame('assistant', end($second['items'])['role']);

        // The whole book when the reader says so; after too many calls the model answers with what it has.
        $this->answers[] = ['status' => 200, 'body' => self::answer(['reply' => 'Pronto.', 'passages' => []])];
        $calls = [];
        for ($i = 0; $i < 16; $i++) {
            $calls[] = ['type' => 'function_call', 'call_id' => "c$i", 'name' => 'read_section', 'arguments' => '{"section":1,"start":null}'];
            $calls[] = ['type' => 'function_call_output', 'call_id' => "c$i", 'output' => 'texto'];
        }
        $whole = ['wholeBook' => true, 'quote' => null, 'quoteSection' => null] + $message;
        self::body($call('POST', 'ai/book-chat', ['id' => $bookId, 'sections' => 5, 'items' => [...$first['items'], ...$second['items']], 'message' => $whole]));
        $this->assertTrue(str_contains($this->sent[2]['body']['input'][6]['content'][0]['text'], 'You may look at the whole book.]'));
        $this->answers[] = ['status' => 200, 'body' => self::answer(['reply' => 'Pronto.', 'passages' => []])];
        self::body($call('POST', 'ai/book-chat', ['id' => $bookId, 'sections' => 5, 'items' => [['role' => 'user', 'content' => 'Oi'], ...array_slice($calls, 0, 31)],
            'outputs' => [['callId' => 'c15', 'output' => 'texto']]]));
        $this->assertSame('none', $this->sent[3]['body']['tool_choice']);

        // Gone back to a passage read before, the limit stays where the reader had got to.
        $this->answers[] = ['status' => 200, 'body' => self::answer(['reply' => 'Ok.', 'passages' => []])];
        self::body($call('POST', 'ai/book-chat', ['id' => $bookId, 'sections' => 5, 'items' => [],
            'message' => ['at' => ['section' => 3, 'title' => '', 'percent' => 21, 'readTo' => 4]] + $message]));
        $this->assertTrue(str_starts_with($this->sent[4]['body']['input'][1]['content'][0]['text'],
            '[Reading section 3, 21% into the book. I went back here: I have read up to section 4. Look only up to there.]'));
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/book-chat', ['id' => $bookId, 'sections' => 5, 'items' => [],
            'message' => ['at' => ['section' => 3, 'title' => '', 'percent' => 21, 'readTo' => 2]] + $message])));

        // Only what this conversation makes is sent.
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/book-chat', ['id' => $bookId, 'sections' => 5, 'items' => [['type' => 'web_search_call']], 'message' => $message])));
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/book-chat', ['id' => $bookId, 'sections' => 5, 'items' => [],
            'message' => ['text' => ' ', 'quote' => null] + $message])));
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/book-chat', ['id' => $bookId, 'sections' => 5, 'items' => [],
            'message' => ['at' => ['section' => 9, 'title' => '', 'percent' => 50]] + $message])));
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/book-chat', ['id' => $bookId, 'sections' => 5, 'items' => [], 'outputs' => [['callId' => 'c1', 'output' => 'x']]])));
        $this->assertSame(404, $call('POST', 'ai/book-chat', ['id' => 'missing', 'sections' => 5, 'items' => [], 'message' => $message])->status);
        $this->assertSame(5, count($this->sent));
    }

    public function testAVoiceConversationStartsWithTheKeyOnTheServer(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $offer = "v=0\r\no=- 4611731400430051336 2 IN IP4 127.0.0.1\r\ns=-\r\n";
        $ask = static fn (array $extra = []): array => $extra + ['id' => $bookId, 'sdp' => $offer, 'sections' => 5,
            'at' => ['section' => 2, 'title' => 'XXV — No Passeio Público', 'percent' => 16, 'readTo' => 3], 'uiLanguage' => 'en'];

        // A key that lists no voice model has no voice conversation.
        self::body($call('GET', 'ai/models'));
        $this->assertSame('ai_no_voice_model', self::errorCode($call('POST', 'ai/voice-call', $ask())));

        // The offer goes to OpenAI with the session; the answer comes back. The key never leaves the server.
        array_push($this->listed, ['id' => 'gpt-realtime', 'created' => 7], ['id' => 'gpt-realtime-mini', 'created' => 8],
            ['id' => 'gpt-4o-mini-transcribe', 'created' => 5], ['id' => 'gpt-4o-transcribe-diarize', 'created' => 9], ['id' => 'gpt-4o-transcribe', 'created' => 4]);
        self::body($call('GET', 'ai/models'));
        self::body($call('POST', 'ai/models', ['voiceLanguage' => 'pt-BR', 'voice' => 'cedar']));
        $this->answers[] = ['status' => 201, 'body' => "v=0\r\no=OpenAI 1 1 IN IP4 0.0.0.0\r\n"];
        $answer = self::body($call('POST', 'ai/voice-call', $ask(['quote' => "Olhos de\n ressaca", 'recent' => [
            ['who' => 'me', 'text' => 'Quem é José Dias?'], ['who' => 'ai', 'text' => 'O agregado da casa.'], ['who' => 'someone', 'text' => 'no']]])));
        $this->assertSame(['sdp' => "v=0\r\no=OpenAI 1 1 IN IP4 0.0.0.0\r\n", 'model' => 'gpt-realtime', 'voice' => 'cedar'], $answer);
        $sent = end($this->sent);
        $this->assertSame([OpenAi::REALTIME_CALLS, $offer], [$sent['url'], $sent['body']['sdp']]);
        $session = json_decode($sent['body']['session'], true);
        $this->assertSame(['realtime', 'gpt-realtime', 'cedar', 'gpt-4o-transcribe', 'semantic_vad'], [$session['type'], $session['model'],
            $session['audio']['output']['voice'], $session['audio']['input']['transcription']['model'], $session['audio']['input']['turn_detection']['type']]);
        foreach (['Speak Brazilian Portuguese', 'The reader is in section 2, "XXV — No Passeio Público", 16% into the book.',
            'They have read up to section 3 and the tools see only that far.', 'not even from your own knowledge of it',
            'They selected this passage to ask about: "Olhos de ressaca"', "Reader: Quem é José Dias?\nYou: O agregado da casa."] as $part) {
            $this->assertTrue(str_contains($session['instructions'], $part), $part);
        }
        $this->assertFalse(str_contains($session['instructions'], 'no'."\n"), 'only the reader\'s and the AI\'s lines');
        $this->assertSame(['search_book', 'read_section', 'table_of_contents'], array_column($session['tools'], 'name'));
        $this->assertSame([['query'], 'integer'], [$session['tools'][0]['parameters']['required'], $session['tools'][0]['parameters']['properties']['section']['type']]);

        // The book's language when the voice speaks it, and the whole book when the reader wants it.
        self::body($call('POST', 'ai/models', ['voiceLanguage' => 'book']));
        $this->answers[] = ['status' => 201, 'body' => "v=0\r\n"];
        self::body($call('POST', 'ai/voice-call', $ask(['wholeBook' => true])));
        $session = json_decode(end($this->sent)['body']['session'], true);
        $this->assertTrue(str_contains($session['instructions'], 'Speak American English'));
        $this->assertTrue(str_contains($session['instructions'], 'you may look at all of it'));
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/voice-call', $ask(['sdp' => 'hello']))));
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/voice-call', $ask(['at' => ['section' => 6, 'title' => '', 'percent' => 1]]))));
    }

    public function testImagesPastedAsReferencesGoWithTheCovers(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $paste = fn (string $bytes) => $this->rawRequest($app, 'POST', ['api' => 'ai/reference-image'], $bytes, $cookies, $csrf);
        $image = static fn (array $color): array => ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(1024, 1536, $color))]]])];
        $metadata = ['title' => 'O Mapa', 'authors' => ['Ada Lovelace']];

        // An image the person pastes is kept, sealed, and named by an id; what isn't an image is refused.
        $pasted = self::jpeg(640, 480, [200, 120, 40]);
        $response = $paste($pasted);
        $this->assertSame(200, $response->status, $response->body);
        $kept = self::body($response)['image'];
        $this->assertSame([640, 480], [$kept['width'], $kept['height']]);
        $this->assertSame(1, preg_match('/^[0-9a-f]{32}$/', $kept['id']));
        $this->assertSame('unreadable_image', self::errorCode($paste('not an image')));
        $this->assertSame([], $this->sent, 'keeping it asks OpenAI nothing');

        // A cover is drawn with it attached, and told what to take from it; an id it doesn't have is left out.
        $this->answers[] = $image([10, 60, 40]);
        $candidate = self::body($call('POST', 'ai/generate-cover', ['id' => $bookId, 'metadata' => $metadata, 'theme' => ['name' => 'Um símbolo', 'idea' => 'One central symbol.'], 'notes' => 'The palette of the photo.',
            'images' => [$kept['id'], str_repeat('a', 32), 7]]))['candidate'];
        $this->assertFalse($candidate['fromModel']);
        $edit = $this->sent[0];
        $this->assertSame('https://api.openai.com/v1/images/edits', $edit['url']);
        $this->assertSame([OpenAi::dataUrl($pasted)], array_column($edit['body']['images'], 'image_url'));
        $this->assertFalse(isset($edit['body']['input_fidelity']), 'a reference, not a picture to keep');
        $this->assertTrue(str_contains($edit['body']['prompt'], "\nThe attached image is a reference the reader gave for this cover. Take from them what the reader's notes or request say to take"));
        $this->assertTrue(str_contains($edit['body']['prompt'], 'Never copy their words, logos or signatures'));

        // An image model that refuses it draws from the words.
        $this->sent = [];
        array_push($this->answers, ['status' => 400, 'body' => '{"error":{"message":"Invalid image."}}'], $image([10, 60, 40]));
        self::body($call('POST', 'ai/generate-cover', ['id' => $bookId, 'metadata' => $metadata, 'theme' => ['name' => 'Um símbolo', 'idea' => 'One central symbol.'], 'images' => [$kept['id']]]));
        $this->assertSame(['images/edits', 'images/generations'], array_map(static fn (array $sent): string => substr($sent['url'], strlen('https://api.openai.com/v1/')), $this->sent));

        // The plan of a set sees it after the books, and says in words what the covers take from it.
        $this->sent = [];
        $planned = ['concept' => 'C.', 'typography' => 'T.', 'layout' => 'L.', 'palette' => 'Ochre from the photo.', 'technique' => 'T.', 'recurringElement' => 'R.', 'volumeMark' => 'V.',
            'covers' => [['bookId' => $bookId, 'titleText' => 'O Mapa', 'subtitleText' => '', 'authorText' => 'Ada Lovelace', 'volumeText' => '', 'motif' => 'M.']]];
        $this->answers[] = ['status' => 200, 'body' => self::answer($planned)];
        self::body($call('POST', 'ai/cover-plan', ['theme' => ['name' => 'Um símbolo', 'idea' => 'One central symbol.'], 'images' => [$kept['id']], 'books' => [['id' => $bookId, 'metadata' => $metadata]]]));
        $content = $this->sent[0]['body']['input'][0]['content'];
        $this->assertSame(['input_text', 'input_text', 'input_image'], array_column($content, 'type'));
        $this->assertTrue(str_starts_with($content[1]['text'], 'The reader attached this image as a reference for the covers.'));
        $this->assertTrue(str_ends_with($content[1]['text'], 'but write in the plan, in words, what the covers take from it.'));
        $this->assertSame(OpenAi::dataUrl($pasted), $content[2]['image_url']);

        // The conversation sees the request's images after what it knows, and a message's with the message.
        $this->sent = [];
        $other = self::body($paste(self::jpeg(300, 300, [0, 0, 200])))['image'];
        $this->answers[] = ['status' => 200, 'body' => self::answer(['reply' => 'Uso o azul da foto.', 'redraw' => []])];
        self::body($call('POST', 'ai/cover-chat', ['id' => $bookId, 'metadata' => $metadata, 'images' => [$kept['id']], 'uiLanguage' => 'pt-BR',
            'log' => [['kind' => 'user', 'text' => 'Este azul.', 'images' => [$other['id']]]]]));
        $input = $this->sent[0]['body']['input'];
        $this->assertSame(['input_text', 'input_text', 'input_image'], array_column($input[0]['content'], 'type'));
        $this->assertSame(OpenAi::dataUrl($pasted), $input[0]['content'][2]['image_url']);
        $this->assertSame(['input_text', 'input_text', 'input_image'], array_column($input[1]['content'], 'type'));
        $this->assertSame('Este azul.', $input[1]['content'][0]['text']);
        $this->assertSame(OpenAi::dataUrl(self::jpeg(300, 300, [0, 0, 200])), $input[1]['content'][2]['image_url']);
        $this->assertTrue(str_contains($this->sent[0]['body']['instructions'], 'The reader may attach images to the request or to a message as references.'));
    }

    public function testEachVoiceHasASampleInTheLanguageItSpeaks(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $offer = "v=0\r\no=- 1 2 IN IP4 127.0.0.1\r\ns=-\r\n";
        $sample = static fn (array $extra = []): array => $extra + ['voice' => 'cedar', 'language' => 'pt-BR', 'sdp' => $offer];

        // A key that lists no voice model has no samples, as it has no voice conversation.
        self::body($call('GET', 'ai/models'));
        $this->assertSame('ai_no_voice_model', self::errorCode($call('POST', 'ai/voice-sample', $sample())));

        // Spoken by the voice conversation's own model, which only listens and says the sentence in the language asked for.
        array_push($this->listed, ['id' => 'gpt-realtime', 'created' => 7], ['id' => 'gpt-realtime-mini', 'created' => 8], ['id' => 'gpt-4o-mini-tts', 'created' => 9]);
        self::body($call('GET', 'ai/models'));
        $this->answers[] = ['status' => 201, 'body' => "v=0\r\no=OpenAI 1 1 IN IP4 0.0.0.0\r\n"];
        $this->assertSame(['sdp' => "v=0\r\no=OpenAI 1 1 IN IP4 0.0.0.0\r\n"], self::body($call('POST', 'ai/voice-sample', $sample())));
        $sent = end($this->sent);
        $this->assertSame([OpenAi::REALTIME_CALLS, $offer], [$sent['url'], $sent['body']['sdp']]);
        $session = json_decode($sent['body']['session'], true);
        $this->assertSame(['realtime', 'gpt-realtime', 'cedar', null], [$session['type'], $session['model'], $session['audio']['output']['voice'],
            $session['audio']['input']['turn_detection']]);
        $this->assertTrue(str_contains($session['instructions'], 'say exactly this sentence in Brazilian Portuguese'));
        $this->assertTrue(str_ends_with($session['instructions'], 'Olá! Eu sou Cedar. Pode me perguntar o que quiser sobre o livro que você está lendo.'));
        $this->assertFalse(isset($session['tools']), 'a sample looks at no book');

        // The model chosen in Settings; a language without its region is the usual one, and one Foliore has no sentence for is English.
        self::body($call('POST', 'ai/models', ['voiceModel' => 'gpt-realtime-mini']));
        $this->answers[] = ['status' => 201, 'body' => "v=0\r\n"];
        self::body($call('POST', 'ai/voice-sample', $sample(['voice' => 'marin', 'language' => 'pt'])));
        $session = json_decode(end($this->sent)['body']['session'], true);
        $this->assertSame('gpt-realtime-mini', $session['model']);
        $this->assertTrue(str_ends_with($session['instructions'], 'Olá! Eu sou Marin. Pode me perguntar o que quiser sobre o livro que você está lendo.'));
        $this->answers[] = ['status' => 201, 'body' => "v=0\r\n"];
        self::body($call('POST', 'ai/voice-sample', $sample(['voice' => 'marin', 'language' => 'xx-YY'])));
        $this->assertTrue(str_ends_with(json_decode(end($this->sent)['body']['session'], true)['instructions'], "Hi! I'm Marin. Ask me anything about the book you're reading."));

        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/voice-sample', $sample(['voice' => 'robot']))));
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/voice-sample', $sample(['sdp' => 'hello']))));
        $this->answers[] = ['status' => 400, 'body' => '{"error":{"message":"Invalid voice."}}'];
        $this->assertSame('ai_request_failed', self::errorCode($call('POST', 'ai/voice-sample', $sample(['voice' => 'ash', 'language' => 'de']))));
    }

    public function testTheConversationBesideABatchChangesTheBooksAsked(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $first = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'O Mapa', 'identifier' => 'urn:uuid:batch-1']));
        $second = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'O Outro Mapa', 'identifier' => 'urn:uuid:batch-2', 'text' => 'Outro texto.']));
        $preview = static fn (string $title, int $index): array => ['title' => $title, 'subtitle' => null, 'authors' => ['Ada Lovelace'], 'sortAuthor' => 'Lovelace, Ada',
            'language' => 'pt-BR', 'publisher' => null, 'publishedDate' => null, 'description' => null, 'tags' => ['Fantasia'], 'isbn' => null,
            'seriesName' => 'Saga dos Mapas', 'seriesIndex' => $index];
        $previews = ['kind' => 'previews', 'books' => [['id' => $first, 'preview' => $preview('O Mapa', 1)], ['id' => $second, 'preview' => $preview('O Outro Mapa', 2)]]];
        $ask = static fn (array $log): array => ['ids' => [$first, $second], 'prompt' => 'Fill in the details.', 'uiLanguage' => 'pt-BR', 'log' => $log];

        // A change brings back only the books it touches, by their number in the batch.
        $this->answers[] = ['status' => 200, 'body' => self::answer(['reply' => 'Troquei a série nos dois.', 'books' => [
            ['book' => 2, 'preview' => ['seriesName' => 'A Saga dos Mapas'] + $preview('O Outro Mapa', 2)],
            ['book' => 9, 'preview' => $preview('Nenhum', 1)],
        ]])];
        $log = [$previews, ['kind' => 'user', 'text' => 'Use "A Saga dos Mapas" no segundo.']];
        $answer = self::body($call('POST', 'ai/metadata-batch-chat', $ask($log)))['answer'];
        $this->assertSame('Troquei a série nos dois.', $answer['reply']);
        $this->assertSame([$second], array_column($answer['books'], 'id'), 'a number outside the batch is left out');
        $this->assertSame('A Saga dos Mapas', $answer['books'][0]['preview']['seriesName']);
        $request = $this->sent[0]['body'];
        $this->assertSame('foliore_metadata_batch_chat', $request['prompt_cache_key']);
        $this->assertTrue(str_contains($request['instructions'], MetadataStandard::ABOUT_INSTRUCTIONS));
        $this->assertTrue(str_contains($request['instructions'], 'return in books every book whose preview changes, by its number'));
        $this->assertTrue(str_contains($request['input'][0]['content'][0]['text'], "The 2 books of this batch, as they are now:\n\nBook 1\nTitle: O Mapa\n"));
        $this->assertTrue(str_contains($request['input'][0]['content'][0]['text'], "\nBook 2\nTitle: O Outro Mapa\n"));
        $said = json_decode($request['input'][1]['content'], true);
        $this->assertSame(['', [1, 2]], [$said['reply'], array_column($said['books'], 'book')]);

        // A question gets a reply alone; what was said before goes first, unchanged, for the cache.
        $this->answers[] = ['status' => 200, 'body' => self::answer(['reply' => 'É como a editora escreve.', 'books' => []])];
        $next = [...$log, ['kind' => 'assistant', 'text' => $answer['reply'], 'books' => $answer['books']], ['kind' => 'user', 'text' => 'Por que "A Saga"?']];
        $this->assertSame(['reply' => 'É como a editora escreve.', 'books' => []], self::body($call('POST', 'ai/metadata-batch-chat', $ask($next)))['answer']);
        $this->assertSame($request['input'], array_slice($this->sent[1]['body']['input'], 0, 3));
        $this->assertSame([2], array_column(json_decode($this->sent[1]['body']['input'][3]['content'], true)['books'], 'book'));

        // Books filled in again from the start, in the middle of the conversation, say so.
        $this->answers[] = ['status' => 200, 'body' => self::answer(['reply' => 'Ok.', 'books' => []])];
        self::body($call('POST', 'ai/metadata-batch-chat', $ask([...$next, $previews, ['kind' => 'user', 'text' => 'E agora?']])));
        $this->assertSame('The reader asked for these books to be filled in again from the start.', $this->sent[2]['body']['input'][5]['content'][0]['text']);
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/metadata-batch-chat', $ask(array_slice($next, 0, 3)))));
        $this->assertSame(404, $call('POST', 'ai/metadata-batch-chat', ['ids' => [$first, 'missing'], 'log' => $log])->status);
    }

    public function testFoundCoversAreCheckedBeforeUse(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $draft = ['title' => 'A Test Book', 'authors' => ['Ada Lovelace']];
        $this->answers[] = ['status' => 200, 'body' => self::answer(['covers' => [
            ['imageUrl' => 'https://images.example.org/cover.jpg', 'pageUrl' => 'https://example.org/book', 'source' => 'Example', 'edition' => '2020'],
            ['imageUrl' => 'https://images.example.org/cover.jpg', 'pageUrl' => null, 'source' => null, 'edition' => null],
            ['imageUrl' => 'http://insecure.example.org/cover.jpg', 'pageUrl' => null, 'source' => null, 'edition' => null],
            ['imageUrl' => 'https://images.example.org/wide.jpg', 'pageUrl' => null, 'source' => null, 'edition' => null],
        ]])];
        $found = self::body($call('POST', 'ai/find-covers', ['id' => $bookId, 'metadata' => $draft]))['found'];
        $this->assertSame([
            ['imageUrl' => 'https://images.example.org/cover.jpg', 'pageUrl' => 'https://example.org/book', 'label' => 'Example · 2020'],
            ['imageUrl' => 'https://images.example.org/wide.jpg', 'pageUrl' => null, 'label' => 'images.example.org'],
        ], $found);
        $this->assertSame('foliore_cover_search', $this->sent[0]['body']['text']['format']['name']);

        $images = ['https://images.example.org/cover.jpg' => self::jpeg(600, 900, [10, 20, 30]), 'https://images.example.org/wide.jpg' => self::jpeg(900, 600, [10, 20, 30])];
        $asked = [];
        $app->aiImageFetch = static function (string $url) use ($images, &$asked): ?string {
            $asked[] = $url;
            return $images[$url] ?? null;
        };
        $kept = self::body($call('POST', 'ai/fetch-cover', ['id' => $bookId, 'imageUrl' => 'https://images.example.org/cover.jpg']))['candidate'];
        $this->assertSame(['width' => 600, 'height' => 900], ['width' => $kept['width'], 'height' => $kept['height']]);
        $this->assertSame(null, self::body($call('POST', 'ai/fetch-cover', ['id' => $bookId, 'imageUrl' => 'https://images.example.org/wide.jpg']))['candidate'], 'not a cover shape');
        $this->assertSame(null, self::body($call('POST', 'ai/fetch-cover', ['id' => $bookId, 'imageUrl' => 'https://192.168.1.10/cover.jpg']))['candidate']);
        $this->assertSame(['https://images.example.org/cover.jpg', 'https://images.example.org/wide.jpg'], $asked, 'private addresses are never asked for');

        $image = $this->request($app, 'GET', 'ai/candidate', null, $cookies, [], '203.0.113.7', ['book' => $bookId, 'id' => $kept['id']]);
        $this->assertSame(200, $image->status);
        $this->assertSame($images['https://images.example.org/cover.jpg'], $image->body);
        $this->assertSame(404, $this->request($app, 'GET', 'ai/candidate', null, $cookies, [], '203.0.113.7', ['book' => $bookId, 'id' => str_repeat('0', 32)])->status);

        $book = self::body($call('POST', 'ai/use-cover', ['id' => $bookId, 'candidate' => $kept['id']]))['book'];
        $this->assertTrue($book['coverFull'] !== null);
        $this->assertSame([], (new CoverPrompts(new Settings(Database::open($app->config()->databasePath()))))->all(), 'a found cover is not a prompt');
    }

    public function testGeneratedCoverBecomesTheSeriesReference(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $first = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Volume One', 'identifier' => 'urn:uuid:one']));
        $second = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Volume Two', 'identifier' => 'urn:uuid:two', 'text' => 'Another text.']));
        foreach ([[$first, 'Volume One', '1'], [$second, 'Volume Two', '2']] as [$id, $title, $index]) {
            $this->assertSame(200, $call('POST', 'books/update', ['id' => $id, 'metadata' => ['title' => $title, 'authors' => ['Ada Lovelace'],
                'seriesName' => 'The Saga', 'seriesIndex' => $index]])->status);
        }
        $this->assertSame(['reference' => null], self::body($call('POST', 'ai/reference', ['id' => $first, 'seriesName' => 'The Saga'])));

        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(512, 768, [90, 30, 30]))]]])];
        $draft = ['title' => 'Volume One', 'authors' => ['Ada Lovelace'], 'seriesName' => 'The Saga', 'description' => 'A quiet start.'];
        $candidate = self::body($call('POST', 'ai/generate-cover', ['id' => $first, 'metadata' => $draft, 'style' => 'Minimalist, quiet editorial style.',
            'brief' => 'Gothic novel on a foggy coast.', 'tags' => ['retro', 'typographic', 'retro', 'unknown'], 'notes' => 'Use deep green.']))['candidate'];
        $request = $this->sent[0];
        $this->assertSame('https://api.openai.com/v1/images/generations', $request['url']);
        $this->assertSame(['model' => 'gpt-image-2.6', 'n' => 1, 'size' => '1024x1536'], self::sortedKeys(array_intersect_key($request['body'], ['model' => 1, 'size' => 1, 'n' => 1])));
        // The designer's instructions, the research, the mixed style tags and the reader's note.
        $prompt = $request['body']['prompt'];
        $this->assertTrue(str_starts_with($prompt, 'You are an award-winning literary book-cover art director.'));
        $this->assertTrue(str_contains($prompt, 'Compose the title silhouette and picture together'));
        $this->assertTrue(str_contains($prompt, 'Make one precise connection between a specific stroke or gap and a feature of the image'));
        $this->assertFalse(str_contains($prompt, CoverDesign::SERIES), 'series metadata alone does not prescribe a layout');
        $this->assertFalse(str_contains(CoverDesign::INSTRUCTIONS, 'glowing sword'), 'image prompt avoids pink-elephant cliché nouns');
        $this->assertFalse(str_contains(CoverDesign::INSTRUCTIONS, 'artificial paper grain'), 'image prompt avoids pink-elephant default texture nouns');
        $this->assertTrue(str_contains(CoverDesign::ART_DIRECTION, 'Reject every lazy template and genre cliché'));
        $this->assertTrue(str_contains($prompt, "Research brief about the book:\nGothic novel on a foggy coast.\n"));
        $this->assertTrue(str_contains($prompt, 'Style asked for, mixed into one coherent look: retro, mid-century print look with period typefaces and a few flat ink colours; typographic, the lettering itself is the main image.'));
        $this->assertTrue(str_contains($prompt, 'Fuse ALL of these styles visibly and intentionally'));
        $single = implode("\n", CoverDesign::direction(null, CoverDesign::tags(['editorial']), null));
        $this->assertFalse(str_contains($single, 'Fuse ALL of these styles'), 'single tag does not repeat fusion guidance');
        $this->assertFalse(str_contains($single, 'never '), 'editorial tag stays purely additive so it mixes cleanly with vintage or textured tags');
        $mixed = implode("\n", CoverDesign::direction(null, CoverDesign::tags(['editorial', 'pulp', 'painterly', 'neon']), null));
        foreach (['contemporary literary editorial design', 'vintage pulp paperback', 'visible brushwork', 'neon glow', 'Fuse ALL of these styles visibly and intentionally'] as $part) {
            $this->assertTrue(str_contains($mixed, $part), 'mixed tags include: ' . $part);
        }
        $this->assertTrue(str_contains($prompt, "Notes from the reader, which come first: Use deep green.\n"));
        $this->assertTrue(str_contains($prompt, "Theme of this version: Minimalist, quiet editorial style.\n"));
        // A cover of one book of a series, without covers of the series chosen as its look, has no volume number.
        $this->assertTrue(str_contains($prompt, CoverDesign::VOLUME_NUMBERS_OFF), 'a book of a series drawn alone');
        $this->assertFalse(str_contains($prompt, CoverDesign::VOLUME_NUMBERS_ON));
        $this->assertFalse(str_contains($prompt, 'Series: The Saga'), 'no series heading or number given to draw');
        $this->assertTrue(str_contains($prompt, CoverDesign::THEME_LEADS), 'the theme leads, not the research');
        $this->assertFalse(str_contains($prompt, 'Series visual reference'));

        $this->now += 5;
        $this->assertSame(200, $call('POST', 'ai/use-cover', ['id' => $first, 'candidate' => $candidate['id']])->status);
        $records = (new CoverPrompts(new Settings(Database::open($app->config()->databasePath()))))->all();
        $this->assertSame(1, count($records));
        $this->assertSame(['bookId' => $first, 'title' => 'Volume One', 'seriesName' => 'The Saga', 'style' => 'Minimalist, quiet editorial style.'],
            ['bookId' => $records[0]->get('bookId'), 'title' => $records[0]->get('title'), 'seriesName' => $records[0]->get('seriesName'), 'style' => $records[0]->get('style')]);
        $this->assertTrue(str_starts_with((string) $records[0], '{"id":"' . $first . '-'), (string) $records[0]);
        $this->assertTrue(str_starts_with((string) $records[0]->get('prompt'), "Book:\nTitle: \"Volume One\"\n"), 'the instructions are not kept with each cover');
        $this->assertTrue(str_contains((string) $records[0], '"seriesIndex":1.0,"coverImagePath":null,'), 'fields the app requires are always there');

        // The next book of the series follows that look.
        $this->assertSame(['reference' => ['bookId' => $first, 'title' => 'Volume One']], self::body($call('POST', 'ai/reference', ['id' => $second, 'seriesName' => 'the saga'])));
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(512, 768, [30, 30, 90]))]]])];
        // Only when asked: new covers are new by default.
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(512, 768, [30, 90, 90]))]]])];
        $call('POST', 'ai/generate-cover', ['id' => $second, 'metadata' => ['title' => 'Volume Two', 'seriesName' => 'The Saga'],
            'theme' => ['name' => 'O porto à noite', 'idea' => 'The harbour at night, seen from far above, in thick gouache.']]);
        $this->assertFalse(str_contains($this->sent[1]['body']['prompt'], 'Series visual reference'));
        // Each version is drawn with the theme the AI chose for it from the book.
        $this->assertTrue(str_contains($this->sent[1]['body']['prompt'], "Theme of this version: The harbour at night, seen from far above, in thick gouache.\n"));
        $next = self::body($call('POST', 'ai/generate-cover', ['id' => $second, 'metadata' => ['title' => 'Volume Two', 'seriesName' => 'The Saga'],
            'theme' => ['name' => 'Uma chave', 'idea' => 'One brass key, very large.'], 'tags' => ['minimal'], 'followReference' => true]))['candidate'];
        $this->assertTrue(str_contains($this->sent[2]['body']['prompt'], "Series visual reference to follow in spirit, without copying:\nReference book: Volume One\n"));
        // An earlier cover drawn with numbers does not bring them to one drawn without.
        $this->assertSame("Book:\nSeries: The Saga\n\nThis cover is one volume. " . CoverDesign::VOLUME_NUMBERS_OFF . "\nSeries: Another #2.5 more\n",
            CoverDesign::withoutVolumeNumbers("Book:\nSeries: The Saga #2\n\nThis cover is one volume. " . CoverDesign::VOLUME_NUMBERS_ON . "\nSeries: Another #2.5 more\n"));
        $this->assertTrue(str_contains($this->sent[2]['body']['prompt'], "Theme of this version: One brass key, very large.\n"));
        $this->now += 5;
        $this->assertSame(200, $call('POST', 'ai/use-cover', ['id' => $second, 'candidate' => $next['id']])->status);
        $records = (new CoverPrompts(new Settings(Database::open($app->config()->databasePath()))))->all();
        $this->assertSame($first, $records[1]->get('referenceBookId'));
        $this->assertSame('ai_cover_expired', self::errorCode($call('POST', 'ai/use-cover', ['id' => $first, 'candidate' => $next['id']])), 'a cover belongs to its book');
    }

    public function testBatchFillsASeriesTogether(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $ids = [];
        foreach (['one' => 'saga 1 - the first map (epub)', 'two' => 'The Second Map', 'three' => 'Third'] as $key => $title) {
            $ids[$key] = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => $title, 'identifier' => "urn:uuid:$key", 'text' => "Text $key."]));
        }
        $this->assertSame(200, $call('POST', 'books/update', ['id' => $ids['three'], 'metadata' => ['title' => 'Third', 'authors' => ['A. Lovelace'],
            'tags' => ['Ficção científica', 'Viagens'], 'description' => 'Old text.']])->status);

        $book = static fn (string $id, string $title, float $index, array $tags, string $language): array => ['id' => $id, 'title' => $title, 'subtitle' => null,
            'authors' => ['Ada Lovelace'], 'sortAuthor' => 'Lovelace, Ada', 'language' => $language, 'publisher' => 'Editora Exemplo', 'publishedDate' => '2021',
            'description' => "About $title.", 'tags' => $tags, 'isbn' => null, 'seriesName' => 'A Saga dos Mapas', 'seriesIndex' => $index];
        $this->answers[] = ['status' => 200, 'body' => self::answer(['books' => [
            $book($ids['two'], 'O Segundo Mapa', 2, ['ficcao cientifica', 'Aventura.'], 'pt_BR'),
            $book($ids['one'], 'O Primeiro Mapa', 1, ['Ficção científica', 'aventura', 'Aventura', 'Mapas', 'Ilhas', 'Mar', 'Navios'], 'pt-BR'),
            $book('someone-else', 'Not asked for', 9, [], 'en'),
        ]])];
        $example = '<p>Começo. ' . str_repeat('á', 1100) . 'Omit this middle.' . str_repeat('界', 600) . '</p><p>Última frase.</p>';
        $answer = self::body($call('POST', 'ai/metadata-batch', ['ids' => [$ids['one'], $ids['two']], 'prompt' => 'Fill these in.',
            'examples' => [['title' => 'O Mapa Zero', 'seriesName' => 'A Saga dos Mapas', 'seriesIndex' => 0, 'tags' => ['Ficção científica'], 'description' => $example], 'not a book']]))['books'];

        $this->assertSame([$ids['one'], $ids['two']], array_column($answer, 'id'), 'in the order asked, only the books asked for');
        $this->assertSame('saga 1 - the first map (epub)', $answer[0]['current']['title'], 'what the book has now, to compare');
        $first = $answer[0]['preview'];
        $this->assertSame('O Primeiro Mapa', $first['title']);
        $this->assertSame(['Ficção científica', 'Aventura', 'Mapas', 'Ilhas', 'Mar', 'Navios'], $first['tags'], 'six tags at most, no repeats');
        $this->assertSame('pt-BR', $answer[1]['preview']['language'], 'a language written another way becomes its code');
        $this->assertSame(['Ficção científica', 'Aventura'], $answer[1]['preview']['tags'], 'the library\'s spelling, first letter capitalized, no trailing dot');
        $this->assertSame(2.0, (float) $answer[1]['preview']['seriesIndex']);

        $request = $this->sent[0];
        $this->assertSame('foliore_metadata_batch', $request['body']['text']['format']['name']);
        $this->assertSame(['id', 'title'], array_slice($request['body']['text']['format']['schema']['properties']['books']['items']['required'], 0, 2));
        $instructions = $request['body']['instructions'];
        $this->assertTrue(str_contains($instructions, 'Treat them as one set.'));
        $this->assertTrue(str_contains($instructions, 'Tags already used in this library: Ficção científica, Viagens.'));
        $text = $request['body']['input'][0]['content'][0]['text'];
        $this->assertTrue(str_starts_with($text, "Fill these in.\n\nFill in these 2 books together.\n\nBook 1 (id: {$ids['one']})\nTitle: saga 1 - the first map (epub)\n"), $text);
        $this->assertTrue(str_contains($text, "Book 2 (id: {$ids['two']})\nTitle: The Second Map\n"));
        $this->assertTrue(str_contains($text, "Use a fresh opening and ending for each book.\n- Title: O Mapa Zero | Authors:  | Sort author:  | Series: A Saga dos Mapas #0 |"), $text);

        $this->assertTrue(str_contains($text, 'About: <p>Começo.') && str_contains($text, '<p>Última frase.</p>'));
        $this->assertFalse(str_contains($text, 'Omit this middle.'), 'long examples have a bounded excerpt');
        $this->assertTrue(str_contains($instructions, 'The About of a later volume must not reveal how earlier volumes end.'));
        $this->assertTrue(str_contains($instructions, 'Unrelated books each need their own tone.'));

        // Nothing is saved until the person applies the previews.
        $stored = $this->request($app, 'GET', 'books/get', null, $cookies, [], '203.0.113.7', ['id' => $ids['two']]);
        $this->assertSame('The Second Map', self::body($stored)['book']['title']);

        // A book the answer left out has no preview; too many books, or a book in the Trash, are refused.
        $this->answers[] = ['status' => 200, 'body' => self::answer(['books' => [$book($ids['three'], 'Terceiro', 3, [], 'pt-BR')]])];
        $answer = self::body($call('POST', 'ai/metadata-batch', ['ids' => [$ids['two'], $ids['three']], 'prompt' => 'Fill.']))['books'];
        $this->assertSame([null, 'Terceiro'], [$answer[0]['preview'], $answer[1]['preview']['title']]);
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/metadata-batch', ['ids' => array_fill(0, 5, $ids['one']), 'prompt' => 'Fill.'])));
        $this->assertSame(200, $call('POST', 'books/trash', ['ids' => [$ids['three']]])->status);
        $this->assertSame('book_not_found', self::errorCode($call('POST', 'ai/metadata-batch', ['ids' => [$ids['three']], 'prompt' => 'Fill.'])));
        $this->assertSame(2, count($this->sent), 'refused requests never reach OpenAI');
    }

    public function testTextLanguageSetting(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/text-language', ['value' => 'klingon'])));
        $this->assertSame(['hasApiKey' => true, 'textLanguage' => 'app'], array_intersect_key(self::body($call('POST', 'ai/text-language', ['value' => 'app']))['ai'], ['hasApiKey' => 1, 'textLanguage' => 1]));
        $empty = ['title' => 'Book', 'subtitle' => null, 'authors' => [], 'sortAuthor' => null, 'language' => 'en', 'publisher' => null,
            'publishedDate' => null, 'description' => null, 'tags' => [], 'isbn' => null, 'seriesName' => null, 'seriesIndex' => null];
        $this->answers[] = ['status' => 200, 'body' => self::answer($empty)];
        $call('POST', 'ai/metadata', ['id' => $bookId, 'metadata' => ['title' => 'Book'], 'prompt' => 'Fill.', 'uiLanguage' => 'pt-BR']);
        $this->assertTrue(str_contains($this->sent[0]['body']['instructions'], '(pt-BR), even when the book is in another language.'));
        $this->assertSame(['hasApiKey' => true, 'textLanguage' => 'book'], array_intersect_key(self::body($call('POST', 'ai/text-language', ['value' => 'book']))['ai'], ['hasApiKey' => 1, 'textLanguage' => 1]));
    }

    public function testSeriesCoversAreDrawnFromTheModel(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $first = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Volume One', 'identifier' => 'urn:uuid:one']));
        $second = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Volume Two', 'identifier' => 'urn:uuid:two', 'text' => 'Another text.']));
        $model = self::jpeg(512, 768, [90, 30, 30]);
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode($model)]]])];
        $chosen = self::body($call('POST', 'ai/generate-cover', ['id' => $first, 'metadata' => ['title' => 'Volume One', 'seriesName' => 'The Saga'],
            'prompt' => 'Covers for a series.', 'style' => 'Woodcut.', 'set' => ['Volume One (The Saga #1)', 'Volume Two (The Saga #2)']]))['candidate'];
        $this->assertTrue(str_contains($this->sent[0]['body']['prompt'], "The covers of this set, in order:\n1. Volume One (The Saga #1)\n2. Volume Two (The Saga #2)\n"));
        $this->assertTrue(str_contains($this->sent[0]['body']['prompt'], "Covers for a series.\n"), 'a prompt an older page sends still counts');

        // The next book is drawn from the chosen image, with its words as the reference.
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(512, 768, [30, 30, 90]))]]])];
        $sibling = self::body($call('POST', 'ai/generate-cover', ['id' => $second, 'metadata' => ['title' => 'Volume Two', 'seriesName' => 'The Saga', 'seriesIndex' => 2],
            'prompt' => 'Covers for a series.', 'style' => 'Series', 'model' => ['book' => $first, 'candidate' => $chosen['id']], 'volumeNumbers' => true]))['candidate'];
        $edit = $this->sent[1];
        $this->assertSame('https://api.openai.com/v1/images/edits', $edit['url']);
        $this->assertSame(['input_fidelity' => 'high', 'model' => 'gpt-image-2.6', 'n' => '1', 'size' => '1024x1536'],
            self::sortedKeys(array_intersect_key($edit['body'], ['model' => 1, 'size' => 1, 'n' => 1, 'input_fidelity' => 1])));
        $this->assertTrue($sibling['fromModel']);
        $this->assertSame(['file' => 'reference.jpg', 'type' => 'image/jpeg', 'bytes' => $model], $edit['body']['image']);
        $this->assertTrue(str_contains($edit['body']['prompt'], "Series: The Saga #2\n"));
        $this->assertTrue(str_contains($edit['body']['prompt'], "Reference book: Volume One\nReference style: Woodcut.\n"));
        $this->assertTrue(str_contains($edit['body']['prompt'], 'The attached image is the first cover of this set'));
        $this->assertTrue(str_contains($edit['body']['prompt'], 'Draw this book\'s cover as its sibling'));
        $this->assertSame(200, $call('POST', 'ai/use-cover', ['id' => $second, 'candidate' => $sibling['id']])->status);

        // A cover already in the library is never the model: the covers drawn are new.
        $this->assertSame('ai_cover_expired', self::errorCode($call('POST', 'ai/generate-cover', ['id' => $first, 'metadata' => ['title' => 'Volume One'],
            'style' => 'Series', 'model' => ['book' => $second, 'cover' => true]])));
        $this->assertSame(2, count($this->sent));

        // An image model without input_fidelity is asked again without it.
        $this->answers[] = ['status' => 400, 'body' => '{"error":{"message":"Unknown parameter: input_fidelity."}}'];
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(512, 768, [90, 90, 30]))]]])];
        $this->assertTrue(self::body($call('POST', 'ai/generate-cover', ['id' => $second, 'metadata' => ['title' => 'Volume Two'], 'style' => 'Series',
            'model' => ['book' => $first, 'candidate' => $chosen['id']]]))['candidate']['fromModel']);
        $this->assertSame('high', $this->sent[2]['body']['input_fidelity']);
        $this->assertFalse(isset($this->sent[3]['body']['input_fidelity']));
        $this->assertSame('https://api.openai.com/v1/images/edits', $this->sent[3]['url']);

        // When OpenAI cannot draw from an image at all, the words alone are used, and the page is told.
        $this->answers[] = ['status' => 400, 'body' => '{"error":{"message":"Invalid file."}}'];
        $this->answers[] = ['status' => 400, 'body' => '{"error":{"message":"Invalid file."}}'];
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(512, 768, [30, 90, 30]))]]])];
        $fromWords = self::body($call('POST', 'ai/generate-cover', ['id' => $second, 'metadata' => ['title' => 'Volume Two'], 'style' => 'Series',
            'model' => ['book' => $first, 'candidate' => $chosen['id']]]))['candidate'];
        $this->assertFalse($fromWords['fromModel']);
        $this->assertSame('https://api.openai.com/v1/images/edits', $this->sent[4]['url']);
        $this->assertSame('image/jpeg', $this->sent[4]['body']['image']['type']);
        $this->assertSame('https://api.openai.com/v1/images/edits', $this->sent[5]['url']);
        $this->assertSame('https://api.openai.com/v1/images/generations', $this->sent[6]['url']);
        $this->assertFalse(str_contains($this->sent[6]['body']['prompt'], 'sibling'));

        // A quota or a rejected key is not retried.
        $this->answers[] = ['status' => 429, 'body' => '{"error":{"code":"insufficient_quota","message":"No credit."}}'];
        $this->assertSame('ai_quota', self::errorCode($call('POST', 'ai/generate-cover', ['id' => $second, 'metadata' => ['title' => 'Volume Two'],
            'style' => 'Series', 'model' => ['book' => $first, 'candidate' => $chosen['id']]])));
        $this->assertSame(8, count($this->sent));
    }

    public function testASetsCoversArePlannedTogetherFirst(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $first = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => '2001', 'identifier' => 'urn:uuid:one']));
        $second = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => '2010', 'identifier' => 'urn:uuid:two', 'text' => 'Another text.']));
        $planned = [
            'concept' => 'A black slab against each book\'s sky.',
            'shelfArc' => 'Moves from cold lunar bone to warm Jovian ochre across the shelf.',
            'typography' => 'Title numerals in Futura Bold, 30% of the width, top left; subtitle in Futura Medium.',
            'layout' => 'Type in the top third, image below.', 'palette' => '#111111 black, #E8DCC4 cream, #D98A3A orange (changes per volume).',
            'technique' => 'Airbrushed gouache.', 'recurringElement' => 'The slab.', 'volumeMark' => 'The year in the title.',
            'covers' => [
                ['bookId' => $first, 'titleText' => '2001:', 'subtitleText' => 'A Space Odyssey', 'authorText' => 'Arthur C. Clarke', 'volumeText' => '',
                    'palette' => '#0E1116 deep space, #E8DCC4 lunar bone, #D98A3A signal orange.', 'composition' => 'Tall vertical slab cropping off the right edge with vast negative space.',
                    'motif' => 'The slab on the Moon.', 'scene' => 'A stark matte-black monolith crops off the right edge above a silver-bone lunar crater under raking side light.'],
                ['bookId' => $second, 'titleText' => '2010:', 'subtitleText' => 'Odyssey Two', 'authorText' => 'Arthur C. Clarke', 'volumeText' => '',
                    'palette' => '#2A1810 umber, #D98A3A ochre cloud, #F2E5C6 ivory.', 'composition' => 'Low horizon curve of Jupiter filling the lower half with small drifting monolith.',
                    'motif' => 'The slab before Jupiter.', 'scene' => 'The swirling ochre curve of Jupiter fills the lower half with a tiny obsidian rectangle suspended against deep umber void.'],
            ],
        ];
        // Default cohesion for cover-plan is collection and volume numbering is off (volumeMark/volumeText cleared even if model sets them).
        $this->answers[] = ['status' => 200, 'body' => self::answer($planned)];
        $plan = self::body($call('POST', 'ai/cover-plan', ['theme' => ['name' => 'O monólito', 'idea' => 'The black slab in each book\'s sky.'], 'tags' => ['retro', 'editorial'], 'notes' => 'Orange and black.', 'books' => [
            ['id' => $first, 'metadata' => ['title' => '2001: A Space Odyssey', 'authors' => ['Arthur C. Clarke'], 'seriesName' => 'Space Odyssey', 'seriesIndex' => 1], 'brief' => 'Hard SF, 1968.'],
            ['id' => $second, 'metadata' => ['title' => '2010: Odyssey Two', 'authors' => ['Arthur C. Clarke'], 'seriesName' => 'Space Odyssey', 'seriesIndex' => 2]],
        ]]))['plan'];
        $this->assertSame(array_merge($planned, ['volumeMark' => 'none']), $plan);
        // With the text model chosen for the text, and nothing to search: the books were researched already.
        $request = $this->sent[0];
        $this->assertSame('https://api.openai.com/v1/responses', $request['url']);
        $this->assertSame('gpt-6', $request['body']['model']);
        $this->assertSame('foliore_cover_plan', $request['body']['text']['format']['name']);
        $this->assertFalse(isset($request['body']['tools']));
        $this->assertTrue(str_starts_with($request['body']['instructions'], 'You are an acclaimed literary art director planning a curated collection'));
        $this->assertTrue(str_contains($request['body']['instructions'], 'Art-direction discipline'));
        $input = $request['body']['input'][0]['content'][0]['text'];
        $this->assertTrue(str_contains($input, "Plan the covers of this set of 2 books, in this order.\nTheme of this set: The black slab in each book's sky.\nVolume numbering: OFF."));
        $this->assertTrue(str_contains($input, "Book 1 (bookId: $first)\nTitle: 2001: A Space Odyssey\n"));
        $this->assertTrue(str_contains($input, "Research brief: Hard SF, 1968.\n\nBook 2 (bookId: $second)"));
        $this->assertTrue(str_contains($input, 'Notes from the reader, which come first: Orange and black.'));

        // Collection mode draws the second cover with low input fidelity so composition and palette stay fresh.
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(512, 768, [20, 20, 20]))]]])];
        $model = self::body($call('POST', 'ai/generate-cover', ['id' => $first, 'metadata' => ['title' => '2001: A Space Odyssey', 'seriesName' => 'Space Odyssey', 'seriesIndex' => 1, 'description' => 'Long marketing blurb.'],
            'brief' => 'Raw multi-motif research brief.', 'set' => ['2001', '2010'],
            'theme' => ['name' => 'Um símbolo', 'idea' => 'One central symbol.'], 'tags' => ['retro'], 'plan' => $plan, 'cohesion' => 'collection', 'volumeNumbers' => false]))['candidate'];
        $prompt = $this->sent[1]['body']['prompt'];
        $this->assertFalse(str_contains($prompt, 'Series: Space Odyssey'), 'no extra heading or #1 when volume numbering is off');
        $this->assertTrue(str_contains($prompt, CoverDesign::VOLUME_NUMBERS_OFF));
        $this->assertTrue(str_contains($prompt, "Shelf rhythm across the collection: Moves from cold lunar bone to warm Jovian ochre across the shelf.\n"));
        $this->assertTrue(str_contains($prompt, "Typography, same family and editorial craft on every cover: Title numerals in Futura Bold, 30% of the width, top left; subtitle in Futura Medium.\n"));
        $this->assertTrue(str_contains($prompt, "This cover, exactly as planned:\nTitle as set: 2001:\nSubtitle line: A Space Odyssey\nAuthor line: Arthur C. Clarke\nVolume mark: (none)\nScene to create: A stark matte-black monolith crops off the right edge above a silver-bone lunar crater under raking side light.\nPalette for this cover: #0E1116 deep space, #E8DCC4 lunar bone, #D98A3A signal orange.\nComposition for this cover: Tall vertical slab cropping off the right edge with vast negative space.\nMotif: The slab on the Moon.\n"));
        $this->assertTrue(strpos($prompt, 'This cover, exactly as planned:') < strpos($prompt, 'Shelf rhythm across the collection:'), 'this cover blueprint leads before shared set context');
        $this->assertFalse(str_contains($prompt, 'Long marketing blurb.'), 'raw marketing blurb omitted on planned covers');
        $this->assertFalse(str_contains($prompt, 'Raw multi-motif research brief.'), 'raw research brief omitted on planned covers');
        $this->assertFalse(str_contains($prompt, 'The covers of this set, in order:'), 'unrelated sibling titles omitted on planned covers');
        $this->assertFalse(str_contains($prompt, 'The slab before Jupiter.'));
        $this->assertFalse(str_contains($prompt, 'Theme of this version'));
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(512, 768, [90, 50, 20]))]]])];
        $call('POST', 'ai/generate-cover', ['id' => $second, 'metadata' => ['title' => '2010: Odyssey Two', 'seriesName' => 'Space Odyssey'],
            'theme' => ['name' => 'Um símbolo', 'idea' => 'One central symbol.'], 'plan' => $plan, 'cohesion' => 'collection', 'volumeNumbers' => false, 'model' => ['book' => $first, 'candidate' => $model['id']]]);
        $this->assertSame('https://api.openai.com/v1/images/edits', $this->sent[2]['url']);
        $this->assertSame('low', $this->sent[2]['body']['input_fidelity']);
        $this->assertTrue(str_contains($this->sent[2]['body']['prompt'], "Title as set: 2010:\nSubtitle line: Odyssey Two\n"));
        $this->assertTrue(str_contains($this->sent[2]['body']['prompt'], 'Do NOT copy its composition, framing or silhouette. Keep a common background only when planned or requested.'));
        $this->assertFalse(str_contains($this->sent[2]['body']['prompt'], 'Series visual reference'), 'the plan holds what the covers share');

        // Uniform mode with volume numbering enabled uses locked-layout plan instructions, keeps volumeMark and high input fidelity.
        $this->answers[] = ['status' => 200, 'body' => self::answer($planned)];
        $numberedPlan = self::body($call('POST', 'ai/cover-plan', ['cohesion' => 'uniform', 'volumeNumbers' => true, 'theme' => ['name' => 'O monólito', 'idea' => 'The black slab.'],
            'books' => [['id' => $first, 'metadata' => ['title' => '2001: A Space Odyssey', 'authors' => ['Arthur C. Clarke']]]]]))['plan'];
        $this->assertSame('The year in the title.', $numberedPlan['volumeMark']);
        $this->assertTrue(str_starts_with($this->sent[3]['body']['instructions'], 'You are the art director of a book series\' covers.'));
        $this->assertTrue(str_contains($this->sent[3]['body']['input'][0]['content'][0]['text'], 'Volume numbering: ON.'));
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(512, 768, [90, 50, 20]))]]])];
        $call('POST', 'ai/generate-cover', ['id' => $second, 'metadata' => ['title' => '2010: Odyssey Two', 'seriesName' => 'Space Odyssey', 'seriesIndex' => 2],
            'theme' => ['name' => 'Um símbolo', 'idea' => 'One central symbol.'], 'plan' => $numberedPlan, 'cohesion' => 'uniform', 'volumeNumbers' => true, 'model' => ['book' => $first, 'candidate' => $model['id']]]);
        $this->assertSame('high', $this->sent[4]['body']['input_fidelity']);
        $this->assertTrue(str_contains($this->sent[4]['body']['prompt'], "Series: Space Odyssey #2\n"));
        $this->assertTrue(str_contains($this->sent[4]['body']['prompt'], 'Typography, identical on every cover:'));
        $this->assertTrue(str_contains($this->sent[4]['body']['prompt'], 'letter construction, stroke endings, weight, case, spacing, title zone and author signature'));

        // A plan that is not one is left out.
        $this->assertSame(null, CoverDesign::plan(['covers' => []]));
        $this->assertSame(400, $call('POST', 'ai/cover-plan', ['books' => []])->status);

        // A new set asked for in the conversation has no theme: the request is its direction.
        $this->answers[] = ['status' => 200, 'body' => self::answer($planned)];
        $call('POST', 'ai/cover-plan', ['changes' => ['from' => 0, 'keep' => '', 'change' => 'A set in woodcut, with the moons in red.', 'label' => 'Xilogravura'],
            'books' => [['id' => $first, 'metadata' => ['title' => '2001: A Space Odyssey', 'authors' => ['Arthur C. Clarke']]]]]);
        $input = $this->sent[5]['body']['input'][0]['content'][0]['text'];
        $this->assertTrue(str_contains($input, "Plan the covers of this set of 1 books, in this order.\nThe reader asked for this set in the conversation, which comes first: A set in woodcut, with the moons in red.\n"));
        $this->assertFalse(str_contains($input, 'Theme of this set'));

        // A revised set asked for in the conversation passes keep + change so the planner updates every cover coherently.
        $this->answers[] = ['status' => 200, 'body' => self::answer($planned)];
        $call('POST', 'ai/cover-plan', ['changes' => ['from' => 1, 'keep' => 'Futura Bold typography.', 'change' => 'Switch to nocturnal palettes.', 'label' => 'Noturno'],
            'books' => [['id' => $first, 'metadata' => ['title' => '2001: A Space Odyssey', 'authors' => ['Arthur C. Clarke']]]]]);
        $revised = $this->sent[6]['body']['input'][0]['content'][0]['text'];
        $this->assertTrue(str_contains($revised, "Keep from the earlier set: Futura Bold typography.\nChange, which comes first: Switch to nocturnal palettes.\n"));
    }

    public function testASetCanShareOneThingOrNothingAndNumberItsVolumesInAStyle(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $first = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Duna', 'identifier' => 'urn:uuid:unity-one']));
        $second = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'O Messias de Duna', 'identifier' => 'urn:uuid:unity-two', 'text' => 'Another text.']));
        $books = [
            ['id' => $first, 'metadata' => ['title' => 'Duna', 'authors' => ['Frank Herbert'], 'seriesName' => 'Duna', 'seriesIndex' => 1, 'language' => 'pt-BR']],
            ['id' => $second, 'metadata' => ['title' => 'O Messias de Duna', 'authors' => ['Frank Herbert'], 'seriesName' => 'Duna', 'seriesIndex' => 2, 'language' => 'pt-BR']],
        ];
        $planned = [
            'concept' => 'Desert worlds.', 'shelfArc' => 'Day to night.', 'typography' => 'Title in Didot Bold caps, top centre, 18% of the height.',
            'layout' => 'varies per cover', 'palette' => 'Each book its own.', 'technique' => 'varies per cover', 'recurringElement' => 'The title block.', 'volumeMark' => 'Roman numeral under the title.',
            'covers' => [
                ['bookId' => $first, 'titleText' => 'DUNA', 'subtitleText' => '', 'authorText' => 'Frank Herbert', 'volumeText' => 'I',
                    'palette' => '#E3B26B sand', 'composition' => 'Low horizon.', 'motif' => 'The worm.', 'scene' => 'A gouache dune sea.'],
                ['bookId' => $second, 'titleText' => 'O MESSIAS DE DUNA', 'subtitleText' => '', 'authorText' => 'Frank Herbert', 'volumeText' => 'II',
                    'palette' => '#1B2340 night', 'composition' => 'Macro of an eye.', 'motif' => 'The blue eyes.', 'scene' => 'A linocut close-up of an eye.'],
            ],
        ];

        // Only the title shared, the volumes in Roman numerals: the planner keeps the title's lettering and frees the rest.
        $this->answers[] = ['status' => 200, 'body' => self::answer($planned)];
        $plan = self::body($call('POST', 'ai/cover-plan', ['cohesion' => 'title', 'volumeNumbers' => true, 'volumeStyle' => 'roman',
            'theme' => ['name' => 'Desertos', 'idea' => 'Desert worlds.'], 'books' => $books]))['plan'];
        $this->assertSame('II', $plan['covers'][1]['volumeText']);
        $instructions = $this->sent[0]['body']['instructions'];
        $this->assertTrue(str_starts_with($instructions, 'You are an acclaimed literary art director planning a set of book covers as a whole'));
        $this->assertTrue(str_contains($instructions, "The reader chose exactly what the covers share: only the title's lettering"));
        $this->assertTrue(str_contains($instructions, 'The covers share only the title\'s lettering'));
        $this->assertFalse(str_contains($instructions, '%SHARES%'));
        $this->assertTrue(str_contains($this->sent[0]['body']['input'][0]['content'][0]['text'], 'Volume numbering: ON. Give each cover its volume\'s number, from its position or series number, as a Roman numeral (I, II, III)'));

        // The first cover is drawn alone; the second beside it, taking the title's lettering and nothing else, at low fidelity.
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(512, 768, [200, 160, 90]))]]])];
        $model = self::body($call('POST', 'ai/generate-cover', ['id' => $first, 'metadata' => $books[0]['metadata'], 'set' => ['Duna', 'O Messias de Duna'],
            'theme' => ['name' => 'Desertos', 'idea' => 'Desert worlds.'], 'plan' => $plan, 'cohesion' => 'title', 'volumeNumbers' => true, 'volumeStyle' => 'roman']))['candidate'];
        $prompt = $this->sent[1]['body']['prompt'];
        $this->assertTrue(str_contains($prompt, "Series: Duna #1\n"));
        $this->assertTrue(str_contains($prompt, "Volume mark: I\n"));
        $this->assertTrue(str_contains($prompt, "Every cover shares only the title's lettering"));
        $this->assertTrue(str_contains($prompt, "Shared element: The title block.\n"));
        $this->assertTrue(str_contains($prompt, CoverDesign::volumeOn('roman')));
        $this->assertTrue(str_contains($prompt, 'The covers share only the title\'s lettering'));
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(512, 768, [30, 40, 80]))]]])];
        $call('POST', 'ai/generate-cover', ['id' => $second, 'metadata' => $books[1]['metadata'], 'set' => ['Duna', 'O Messias de Duna'],
            'theme' => ['name' => 'Desertos', 'idea' => 'Desert worlds.'], 'plan' => $plan, 'cohesion' => 'title', 'volumeNumbers' => true, 'volumeStyle' => 'roman',
            'model' => ['book' => $first, 'candidate' => $model['id']]]);
        $this->assertSame('https://api.openai.com/v1/images/edits', $this->sent[2]['url']);
        $this->assertSame('low', $this->sent[2]['body']['input_fidelity']);
        $sibling = $this->sent[2]['body']['prompt'];
        $this->assertTrue(str_contains($sibling, "attached image is the first cover of this set, shown ONLY for what the covers share: only the title's lettering"));
        $this->assertTrue(str_contains($sibling, 'nor its colours, artistic medium'));
        $this->assertTrue(str_contains($sibling, "Volume mark: II\n"));

        // Independent covers share nothing: the set's first cover is not attached, and the plan says each is its own design.
        $this->answers[] = ['status' => 200, 'body' => self::answer($planned)];
        $free = self::body($call('POST', 'ai/cover-plan', ['cohesion' => 'free', 'theme' => ['name' => 'Desertos', 'idea' => 'Desert worlds.'], 'books' => $books]))['plan'];
        $this->assertTrue(str_contains($this->sent[3]['body']['instructions'], 'The reader chose independent covers'));
        $this->assertSame('', $free['covers'][0]['volumeText']);
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(512, 768, [30, 40, 80]))]]])];
        $call('POST', 'ai/generate-cover', ['id' => $second, 'metadata' => $books[1]['metadata'], 'set' => ['Duna', 'O Messias de Duna'],
            'theme' => ['name' => 'Desertos', 'idea' => 'Desert worlds.'], 'plan' => $free, 'cohesion' => 'free', 'volumeNumbers' => false,
            'model' => ['book' => $first, 'candidate' => $model['id']]]);
        $this->assertSame('https://api.openai.com/v1/images/generations', $this->sent[4]['url']);
        $this->assertTrue(str_contains($this->sent[4]['body']['prompt'], 'each cover is its own design, as planned for it'));
        $this->assertTrue(str_contains($this->sent[4]['body']['prompt'], CoverDesign::VOLUME_NUMBERS_OFF));

        // Every unity and volume style the page offers is known, and anything else falls back.
        foreach (['collection', 'uniform', 'lettering', 'title', 'author', 'technique', 'palette', 'frame', 'free'] as $cohesion) {
            $this->assertSame($cohesion, CoverDesign::cohesion($cohesion));
            $this->assertTrue(CoverDesign::unity($cohesion) !== '');
            $this->assertFalse(str_contains(CoverDesign::planInstructions($cohesion), '%'));
        }
        $this->assertSame('collection', CoverDesign::cohesion('spine'));
        $this->assertSame(['auto', 'arabic', 'roman', 'words', 'label', 'series', 'badge', 'large'], CoverDesign::volumeStyles());
        $this->assertSame('auto', CoverDesign::volumeStyle('gothic'));
        $this->assertSame(CoverDesign::VOLUME_NUMBERS_ON, CoverDesign::volumeLine(true));
        // A prompt kept with a numbered cover loses its numbers, whatever their style, for a cover drawn without.
        $this->assertSame(CoverDesign::VOLUME_NUMBERS_OFF . "\nSeries: Duna", CoverDesign::withoutVolumeNumbers(CoverDesign::volumeOn('badge') . "\nSeries: Duna #2"));
    }

    public function testTheAiChoosesTheCoversThemesFromTheBooks(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $first = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'One', 'identifier' => 'urn:uuid:one']));
        $second = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Two', 'identifier' => 'urn:uuid:two', 'text' => 'Another text.']));
        $book = ['id' => $first, 'metadata' => ['title' => 'O Mapa', 'authors' => ['Ada Lovelace'], 'description' => 'A cartographer at sea.'], 'brief' => 'Maritime fantasy.'];
        $this->answers[] = ['status' => 200, 'body' => self::answer(['themes' => [
            ['name' => 'A bússola', 'idea' => 'A compass rose that is also a whirlpool; linocut in two inks.'],
            ['name' => 'Vazio', 'idea' => '   '],
            ['name' => 'O fim do mar', 'idea' => 'The edge of the sea seen from above, the type falling over it.'],
            ['name' => 'Demais', 'idea' => 'One too many.'],
        ]])];
        $themes = self::body($call('POST', 'ai/cover-themes', ['books' => [$book], 'count' => 2, 'tags' => ['retro'], 'notes' => 'Deep blue.',
            'drawn' => ['Um mapa', ' ', 7, ['name' => 'O farol', 'idea' => "A lighthouse beam  cutting\nthe fog. " . str_repeat('Long. ', 80)], ['name' => 'um mapa']], 'uiLanguage' => 'pt-BR']))['themes'];
        // As many as asked for, and only themes with an idea.
        $this->assertSame([
            ['name' => 'A bússola', 'idea' => 'A compass rose that is also a whirlpool; linocut in two inks.'],
            ['name' => 'O fim do mar', 'idea' => 'The edge of the sea seen from above, the type falling over it.'],
        ], $themes);
        // With the text model, from the research already made: nothing is searched.
        $request = $this->sent[0];
        $this->assertSame('https://api.openai.com/v1/responses', $request['url']);
        $this->assertSame('foliore_cover_themes', $request['body']['text']['format']['name']);
        $this->assertSame('foliore_cover_themes', $request['body']['prompt_cache_key']);
        $this->assertFalse(isset($request['body']['tools']));
        $this->assertTrue(str_starts_with($request['body']['instructions'], 'You are the art director of these book covers'));
        $this->assertTrue(str_contains($request['body']['instructions'], 'only as examples and never as a menu'));
        $this->assertTrue(str_contains($request['body']['instructions'], 'You are an award-winning literary book-cover art director.'), 'the standard every cover meets');
        $input = $request['body']['input'][0]['content'][0]['text'];
        // The book first, then the choices, then what is asked: the same book's requests start the same, for the prompt cache.
        $this->assertTrue(str_starts_with($input, "The book:\n\nBook 1 (bookId: $first)\nTitle: O Mapa\n"));
        $this->assertTrue(str_contains($input, "About, spoiler-free: A cartographer at sea.\nResearch brief: Maritime fantasy.\n"));
        $this->assertTrue(str_contains($input, 'Style asked for, mixed into one coherent look: retro'));
        $this->assertTrue(str_contains($input, 'Notes from the reader, which come first: Deep blue.'));
        // The themes drawn before, each with what it was about (cut short), for the new ones to take other subjects; a name only from an older page.
        $this->assertTrue(str_contains($input, "The reader's language: pt-BR.\nChoose 2 themes, one for each cover of this book.\n\n"
            . "Themes already drawn, not to repeat: each new theme takes a central subject, composition and treatment unlike all of these:\n- Um mapa\n- O farol: A lighthouse beam cutting the fog. Long."));
        $this->assertTrue(str_ends_with($input, "…\n"));
        $this->assertSame(2, substr_count($input, "\n- "));
        $this->assertTrue(str_contains($request['body']['instructions'], 'Never build two themes on the same central motif'));
        $this->assertFalse(str_contains($input, 'library'));

        // A series' sets: one theme each, shared by every book of the set; with covers of the library as the look, only the image.
        $this->answers[] = ['status' => 200, 'body' => self::answer(['themes' => [['name' => 'Ilhas', 'idea' => 'One island per book.']]])];
        $sets = self::body($call('POST', 'ai/cover-themes', ['books' => [$book, ['id' => $second, 'metadata' => ['title' => 'O Mar', 'seriesName' => 'Mapas', 'seriesIndex' => 2]]],
            'count' => 9, 'sets' => true, 'references' => [$first]]))['themes'];
        $this->assertSame([['name' => 'Ilhas', 'idea' => 'One island per book.']], $sets);
        $input = $this->sent[1]['body']['input'][0]['content'][0]['text'];
        $this->assertTrue(str_starts_with($input, "The books of this series, in reading order:\n\nBook 1 (bookId: $first)\n"));
        $this->assertTrue(str_contains($input, "Book 2 (bookId: $second)\nTitle: O Mar\n"));
        $this->assertTrue(str_contains($input, 'The reader chose covers from the library as the series\' look, which every cover keeps: the themes are only about the image.'));
        $this->assertTrue(str_contains($input, 'Cohesion mode: same collection'));
        $this->assertTrue(str_contains($input, 'Choose 4 themes, one for each set of covers of these books, shared by every book of the set.'), 'at most as many as a request draws');
        $this->assertSame(1, count($this->sent[1]['body']['input'][0]['content']), 'the covers of the library are not sent');

        // No theme in the answer is a failure; no books, a mistake of the page.
        $this->answers[] = ['status' => 200, 'body' => self::answer(['themes' => [['name' => 'Nada', 'idea' => '']]])];
        $this->assertSame('ai_request_failed', self::errorCode($call('POST', 'ai/cover-themes', ['books' => [$book], 'count' => 1])));
        $this->assertSame(400, $call('POST', 'ai/cover-themes', ['books' => [], 'count' => 1])->status);
        $this->assertSame(null, CoverDesign::theme(['name' => 'Só nome']));
        $this->assertSame(['name' => '', 'idea' => 'An idea.'], CoverDesign::theme(['idea' => ' An idea. ']));

        // Single-book themes request full art-director blueprints (composition, typography, palette, technique, scene); sets request name + idea.
        $this->assertSame(['name', 'idea', 'composition', 'typography', 'interaction', 'palette', 'technique', 'scene'],
            $this->sent[0]['body']['text']['format']['schema']['properties']['themes']['items']['required']);
        $this->assertSame(['name', 'idea'],
            $this->sent[1]['body']['text']['format']['schema']['properties']['themes']['items']['required']);
        $this->assertTrue(str_contains($this->sent[0]['body']['instructions'], 'Art-direction discipline'));
        $rich = [
            'name' => 'Maré tipográfica',
            'idea' => 'Oversized title drowned by a dark indigo wave.',
            'composition' => 'Extreme macro crop with stacked display type woven behind the wave crest.',
            'typography' => 'Ultra-condensed grotesque in stark bone-white.',
            'palette' => '#0B132B deep navy, #F4F1EA bone, #FF3366 electric coral.',
            'technique' => 'Thick gouache brushwork fused with sharp contemporary editorial typography and neon rim glow.',
            'scene' => 'A towering indigo gouache wave curls diagonally across the right two-thirds, submerging massive bone-white display letters under electric coral light.',
        ];
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(512, 768, [20, 30, 60]))]]])];
        $call('POST', 'ai/generate-cover', ['id' => $first, 'metadata' => ['title' => 'O Mapa', 'authors' => ['Ada Lovelace'], 'description' => 'Raw marketing blurb.'],
            'brief' => 'Raw multi-motif research brief.', 'tags' => ['editorial', 'painterly', 'neon'], 'theme' => $rich]);
        $richPrompt = end($this->sent)['body']['prompt'];
        $this->assertTrue(str_contains($richPrompt, "Art direction for this cover:\nScene to create: A towering indigo gouache wave"));
        $this->assertTrue(str_contains($richPrompt, 'Composition & layout: Extreme macro crop'));
        $this->assertTrue(str_contains($richPrompt, 'Typography: Ultra-condensed grotesque'));
        $this->assertTrue(str_contains($richPrompt, 'Palette & lighting: #0B132B deep navy'));
        $this->assertTrue(str_contains($richPrompt, 'Medium & finish: Thick gouache brushwork'));
        $this->assertFalse(str_contains($richPrompt, 'Raw marketing blurb.'), 'rich single-cover blueprint drops raw blurb noise');
        $this->assertFalse(str_contains($richPrompt, 'Raw multi-motif research brief.'), 'rich single-cover blueprint drops competing raw research motifs');
        $drawnLines = implode("\n", CoverDesign::drawnLines(CoverDesign::drawnThemes([$rich])));
        $this->assertTrue(str_contains($drawnLines, '[Composition: Extreme macro crop'), 'drawn history tracks prior compositional archetype');
    }

    public function testCoverDownloadsOnlyGoToPublicAddresses(): void
    {
        foreach ([
            'https://covers.example.org/a.jpg' => true, 'https://93.184.216.34/a.jpg' => true, 'https://example.org:443/a.jpg' => true,
            'http://covers.example.org/a.jpg' => false, 'https://example.org:8443/a.jpg' => false, 'https://user@example.org/a.jpg' => false,
            'https://localhost/a.jpg' => false, 'https://intranet/a.jpg' => false, 'https://127.0.0.1/a.jpg' => false, 'https://10.1.2.3/a.jpg' => false,
            'https://172.16.0.1/a.jpg' => false, 'https://192.168.0.1/a.jpg' => false, 'https://169.254.169.254/a.jpg' => false,
            'https://100.64.0.1/a.jpg' => false, 'https://0.0.0.0/a.jpg' => false, 'https://[::1]/a.jpg' => false, 'ftp://example.org/a.jpg' => false,
        ] as $url => $allowed) {
            $this->assertSame($allowed, CoverDownload::allowedAddress($url), $url);
        }
    }

    /** A Responses API answer whose message is the JSON payload (in a code fence when asked). */
    public function testClaudeWritesTheTextAndOpenAiDrawsTheCovers(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $capable = ['structured_outputs' => ['supported' => true], 'effort' => ['supported' => true],
            'thinking' => ['supported' => true, 'types' => ['adaptive' => ['supported' => true]]]];
        $this->claudeListed = [
            ['type' => 'model', 'id' => 'claude-sonnet-5-5', 'created_at' => '2026-10-10T00:00:00Z', 'capabilities' => $capable],
            ['type' => 'model', 'id' => 'claude-opus-5-5', 'created_at' => '2026-10-01T00:00:00Z', 'capabilities' => $capable],
        ];
        $flags = static fn (array $ai): array => array_intersect_key($ai, ['hasApiKey' => 1, 'hasOpenAiKey' => 1, 'hasAnthropicKey' => 1]);

        // A second key, Anthropic's, sealed like OpenAI's.
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/key', ['apiKey' => 'sk-ant-test-0123456789', 'provider' => 'google'])));
        $saved = self::body($call('POST', 'ai/key', ['apiKey' => 'sk-ant-test-0123456789', 'provider' => 'anthropic']))['ai'];
        $this->assertSame(['hasApiKey' => true, 'hasOpenAiKey' => true, 'hasAnthropicKey' => true], $flags($saved));
        $stored = (string) (new Settings(Database::open($app->config()->databasePath())))->get('ai.anthropic.apiKey');
        $this->assertTrue($stored !== '' && !str_contains($stored, 'sk-ant'), 'the key is sealed');
        // OpenAI writes the text until Claude is chosen for it.
        $this->assertSame(['openai', 'openai'], [$saved['inUse']['textProvider'], $saved['inUse']['metadataProvider']]);

        // Settings list Claude's models too; "the newest" is the newest Opus.
        $listed = self::body($call('GET', 'ai/models'))['models'];
        $this->assertSame(['claude-sonnet-5-5', 'claude-opus-5-5'], array_column($listed['claude'], 'id'));
        $this->assertSame('claude-opus-5-5', $listed['newest']['claude']);
        $this->assertSame('gpt-6', $listed['newest']['text']);

        $chosen = self::body($call('POST', 'ai/models', ['metadataProvider' => 'anthropic', 'coversProvider' => 'anthropic']))['ai'];
        $this->assertSame(['anthropic', 'claude-opus-5-5', 'anthropic', 'claude-opus-5-5'],
            [$chosen['inUse']['metadataProvider'], $chosen['inUse']['metadata'], $chosen['inUse']['textProvider'], $chosen['inUse']['text']]);
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/models', ['metadataProvider' => 'google'])));

        // The book's details come from Claude, with the same prompt, the effort chosen and Anthropic's key.
        $claudeAnswer = static fn (array $payload): array => ['status' => 200, 'body' => (string) json_encode(['type' => 'message', 'model' => 'claude-opus-5-5',
            'content' => [['type' => 'text', 'text' => json_encode($payload)]], 'stop_reason' => 'end_turn'])];
        $this->answers[] = $claudeAnswer(['title' => 'Dom Casmurro', 'authors' => ['Machado de Assis']] + self::emptyMetadata());
        $preview = self::body($call('POST', 'ai/metadata', ['id' => $bookId, 'metadata' => ['title' => 'Book'], 'prompt' => 'Fill.']))['preview'];
        $this->assertSame(['Dom Casmurro', ['Machado de Assis']], [$preview['title'], $preview['authors']]);
        ['url' => $url, 'apiKey' => $apiKey, 'body' => $body] = $this->sent[0];
        $this->assertSame([Claude::MESSAGES, 'sk-ant-test-0123456789', 'claude-opus-5-5', 'medium'], [$url, $apiKey, $body['model'], $body['output_config']['effort']]);
        $this->assertTrue(str_contains($body['system'][0]['text'], 'Rewrite every field to this standard'));
        $this->assertSame('json_schema', $body['output_config']['format']['type']);
        $this->assertSame(['web_search', 'web_fetch'], array_column($body['tools'], 'name'));

        // The research for the covers is Claude's; the cover itself is drawn by OpenAI, with OpenAI's key.
        $this->sent = [];
        $this->answers[] = $claudeAnswer(['brief' => 'Gothic novel.', 'summary' => null]);
        $this->assertSame('Gothic novel.', self::body($call('POST', 'ai/cover-brief', ['id' => $bookId, 'metadata' => ['title' => 'Dom Casmurro']]))['brief']);
        $this->assertSame(Claude::MESSAGES, $this->sent[0]['url']);
        $this->sent = [];
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(512, 768, [90, 30, 30]))]]])];
        $this->assertSame(200, $call('POST', 'ai/generate-cover', ['id' => $bookId, 'metadata' => ['title' => 'Dom Casmurro'], 'brief' => 'Gothic novel.'])->status);
        $this->assertSame(['https://api.openai.com/v1/images/generations', 'sk-test-0123456789'], [$this->sent[0]['url'], $this->sent[0]['apiKey']]);

        // Without OpenAI's key, Claude still writes; drawing and the reader's conversation need OpenAI.
        $alone = self::body($call('POST', 'ai/key-clear', []))['ai'];
        $this->assertSame(['hasApiKey' => true, 'hasOpenAiKey' => false, 'hasAnthropicKey' => true], $flags($alone));
        $this->assertSame('anthropic', $alone['inUse']['metadataProvider']);
        $this->sent = [];
        $this->answers[] = $claudeAnswer(self::emptyMetadata());
        $this->assertSame(200, $call('POST', 'ai/metadata', ['id' => $bookId, 'metadata' => ['title' => 'Book'], 'prompt' => 'Fill.'])->status);
        $this->assertSame(Claude::MESSAGES, $this->sent[0]['url']);
        $this->assertSame('ai_openai_needed', self::errorCode($call('POST', 'ai/generate-cover', ['id' => $bookId, 'metadata' => ['title' => 'Dom Casmurro'], 'brief' => 'Gothic.'])));
        $this->assertSame('ai_openai_needed', self::errorCode($call('POST', 'ai/book-chat', ['id' => $bookId, 'sections' => 5, 'items' => [],
            'message' => ['text' => 'Oi?', 'quote' => 'Olhos de ressaca.', 'quoteSection' => 3, 'at' => ['section' => 3, 'title' => 'XXXII', 'percent' => 21],
                'wholeBook' => false]])));

        // Anthropic's own failures are named as Anthropic's.
        $this->answers[] = ['status' => 401, 'body' => '{"type":"error","error":{"type":"authentication_error","message":"invalid x-api-key"}}'];
        $this->assertSame('ai_anthropic_key_rejected', self::errorCode($call('POST', 'ai/metadata', ['id' => $bookId, 'metadata' => ['title' => 'Book'], 'prompt' => 'Fill.'])));
        $this->answers[] = ['status' => 400, 'body' => '{"type":"error","error":{"type":"invalid_request_error","message":"Your credit balance is too low to access the Anthropic API."}}'];
        $this->assertSame('ai_anthropic_quota', self::errorCode($call('POST', 'ai/metadata', ['id' => $bookId, 'metadata' => ['title' => 'Book'], 'prompt' => 'Fill.'])));

        $this->assertSame(['hasApiKey' => false, 'hasOpenAiKey' => false, 'hasAnthropicKey' => false],
            $flags(self::body($call('POST', 'ai/key-clear', ['provider' => 'anthropic']))['ai']));
        $this->assertSame('ai_not_configured', self::errorCode($call('POST', 'ai/metadata', ['id' => $bookId, 'metadata' => ['title' => 'Book'], 'prompt' => 'Fill.'])));
    }

    public function testGeminiWritesDrawsAndTalks(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $model = static fn (string $id, array $methods = ['generateContent']): array => ['name' => 'models/' . $id, 'supportedGenerationMethods' => $methods, 'thinking' => true];
        $this->geminiListed = [$model('gemini-4-carbon'), $model('gemini-4-hydrogen'), $model('gemini-nano-banana-3'), $model('gemini-4-live', ['bidiGenerateContent'])];
        $flags = static fn (array $ai): array => array_intersect_key($ai, ['hasApiKey' => 1, 'hasOpenAiKey' => 1, 'hasGeminiKey' => 1, 'canDraw' => 1]);
        $interaction = static fn (array $steps): array => ['status' => 200, 'body' => (string) json_encode(['status' => 'completed', 'steps' => $steps])];
        $text = static fn (string $text): array => ['type' => 'model_output', 'content' => [['type' => 'text', 'text' => $text]]];
        $suggestions = '<div class="container"><a class="chip" href="https://www.google.com/search?q=Dom+Casmurro">Dom Casmurro</a></div>';

        // Google's key, sealed like the others.
        $saved = self::body($call('POST', 'ai/key', ['apiKey' => 'AIza-test-0123456789', 'provider' => 'gemini']))['ai'];
        $this->assertSame(['hasApiKey' => true, 'hasOpenAiKey' => true, 'hasGeminiKey' => true, 'canDraw' => true], $flags($saved));
        $stored = (string) (new Settings(Database::open($app->config()->databasePath())))->get('ai.gemini.apiKey');
        $this->assertTrue($stored !== '' && !str_contains($stored, 'AIza'), 'the key is sealed');
        $this->assertSame(['openai', 'openai', 'openai', 'openai'], [$saved['inUse']['textProvider'], $saved['inUse']['metadataProvider'],
            $saved['inUse']['imageProvider'], $saved['inUse']['chatProvider']]);

        // Settings list Gemini's models: text, images and voices, the newest of each.
        $listed = self::body($call('GET', 'ai/models'))['models'];
        $this->assertSame([['gemini-4-carbon', 'gemini-4-hydrogen'], ['gemini-nano-banana-3'], ['gemini-4-live']],
            [array_column($listed['gemini']['text'], 'id'), array_column($listed['gemini']['image'], 'id'), array_column($listed['gemini']['voice'], 'id')]);
        $this->assertSame(['gemini-4-carbon', 'gemini-nano-banana-3', 'gemini-4-live'],
            [$listed['newest']['gemini'], $listed['newest']['geminiImage'], $listed['newest']['geminiVoice']]);
        $chosen = self::body($call('POST', 'ai/models', ['metadataProvider' => 'gemini', 'imageProvider' => 'gemini', 'chatProvider' => 'gemini']))['ai'];
        $this->assertSame(['gemini', 'gemini-4-carbon', 'gemini', 'gemini-nano-banana-3', 'gemini', 'gemini-4-carbon'], [$chosen['inUse']['metadataProvider'],
            $chosen['inUse']['metadata'], $chosen['inUse']['imageProvider'], $chosen['inUse']['image'], $chosen['inUse']['chatProvider'], $chosen['inUse']['chat']]);
        // Gemini draws every proportion but 5:8, and redraws larger.
        $this->assertSame([['2:3', '3:4', '1:1'], true], [$chosen['imageRatios'], $chosen['imageAnySize']]);
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/models', ['imageProvider' => 'anthropic'])));

        // The book's details come from Gemini with Google's key, searched on Google; its suggestions come with the preview.
        $this->answers[] = $interaction([
            ['type' => 'google_search_call', 'id' => 'g1'],
            ['type' => 'google_search_result', 'call_id' => 'g1', 'result' => [['search_suggestions' => $suggestions]]],
            $text((string) json_encode(['title' => 'Dom Casmurro', 'authors' => ['Machado de Assis']] + self::emptyMetadata())),
        ]);
        $answer = self::body($call('POST', 'ai/metadata', ['id' => $bookId, 'metadata' => ['title' => 'Book'], 'prompt' => 'Fill.']));
        $this->assertSame(['Dom Casmurro', [$suggestions]], [$answer['preview']['title'], $answer['search']]);
        ['url' => $url, 'apiKey' => $apiKey, 'body' => $body] = $this->sent[0];
        $this->assertSame([Gemini::INTERACTIONS, 'AIza-test-0123456789', 'gemini-4-carbon', 'medium'], [$url, $apiKey, $body['model'], $body['generation_config']['thinking_level']]);
        $this->assertTrue(str_contains($body['system_instruction'], 'Rewrite every field to this standard'));
        $this->assertSame(['google_search', 'url_context'], array_column($body['tools'], 'type'));
        $this->assertSame('application/json', $body['response_format']['mime_type']);

        // The newest, when the key's plan can't use it and it was not chosen, gives way to the next.
        $this->sent = [];
        $this->answers[] = ['status' => 429, 'body' => '{"error":{"code":"quota_exceeded","message":"Quota exceeded for metric: generate_content_free_tier_requests, limit: 0"}}'];
        $this->answers[] = $interaction([$text((string) json_encode(self::emptyMetadata()))]);
        $this->assertSame(200, $call('POST', 'ai/metadata', ['id' => $bookId, 'metadata' => ['title' => 'Book'], 'prompt' => 'Fill.'])->status);
        $this->assertSame(['gemini-4-carbon', 'gemini-4-hydrogen'], array_map(static fn (array $sent): string => $sent['body']['model'], $this->sent));

        // The cover is drawn by Gemini, at the size of the proportions asked for.
        $this->sent = [];
        $this->answers[] = $interaction([['type' => 'model_output', 'content' => [['type' => 'image', 'mime_type' => 'image/jpeg',
            'data' => base64_encode(self::jpeg(832, 1248, [90, 30, 30]))]]]]);
        $this->assertSame(200, $call('POST', 'ai/generate-cover', ['id' => $bookId, 'metadata' => ['title' => 'Dom Casmurro'], 'brief' => 'Gothic novel.'])->status);
        $this->assertSame([Gemini::INTERACTIONS, 'AIza-test-0123456789', 'gemini-nano-banana-3', 'image', '2:3'], [$this->sent[0]['url'], $this->sent[0]['apiKey'],
            $this->sent[0]['body']['model'], $this->sent[0]['body']['response_format']['type'], $this->sent[0]['body']['response_format']['aspect_ratio']]);

        // The voice conversation: a token for one conversation, with the setup in it; the key stays here.
        $chosen = self::body($call('POST', 'ai/models', ['voiceProvider' => 'gemini', 'geminiVoice' => 'Kore', 'voiceLanguage' => 'pt-BR']))['ai'];
        $this->assertSame(['gemini', 'gemini-4-live', 'Kore'], [$chosen['inUse']['voiceProvider'], $chosen['inUse']['voice'], $chosen['inUse']['voiceName']]);
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/models', ['geminiVoice' => 'marin'])));
        $this->sent = [];
        $this->answers[] = ['status' => 200, 'body' => '{"name":"auth_tokens/abc123"}'];
        $voice = self::body($call('POST', 'ai/voice-call', ['id' => $bookId, 'sections' => 5, 'uiLanguage' => 'en',
            'at' => ['section' => 2, 'title' => 'XXV', 'percent' => 16, 'readTo' => 3]]));
        $this->assertSame(['provider' => 'gemini', 'token' => 'auth_tokens/abc123', 'socket' => Gemini::LIVE_SOCKET, 'model' => 'gemini-4-live', 'voice' => 'Kore'], $voice);
        $setup = $this->sent[0]['body']['bidiGenerateContentSetup'];
        $this->assertSame([Gemini::AUTH_TOKENS, 1, 'models/gemini-4-live', 'Kore', 'pt-BR'], [$this->sent[0]['url'], $this->sent[0]['body']['uses'], $setup['model'],
            $setup['generationConfig']['speechConfig']['voiceConfig']['prebuiltVoiceConfig']['voiceName'], $setup['generationConfig']['speechConfig']['languageCode']]);
        $this->assertTrue(str_contains($setup['systemInstruction']['parts'][0]['text'], 'Speak Brazilian Portuguese'));
        $this->assertSame(['search_book', 'read_section', 'table_of_contents'], array_column($setup['tools'][0]['functionDeclarations'], 'name'));
        // A voice's sample in Settings, said by the same model.
        $this->answers[] = ['status' => 200, 'body' => '{"name":"auth_tokens/sample"}'];
        $sample = self::body($call('POST', 'ai/voice-sample', ['voice' => 'Puck', 'language' => 'en-US', 'provider' => 'gemini']));
        $this->assertSame(['gemini', 'auth_tokens/sample', 'gemini-4-live'], [$sample['provider'], $sample['token'], $sample['model']]);
        $this->assertSame('Puck', end($this->sent)['body']['bidiGenerateContentSetup']['generationConfig']['speechConfig']['voiceConfig']['prebuiltVoiceConfig']['voiceName']);
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/voice-sample', ['voice' => 'cedar', 'language' => 'en-US', 'provider' => 'gemini'])));

        // Google's own failures are named as Google's.
        $this->answers[] = ['status' => 400, 'body' => '{"error":{"code":400,"message":"API key not valid.","status":"INVALID_ARGUMENT","details":[{"reason":"API_KEY_INVALID"}]}}'];
        $this->assertSame('ai_gemini_key_rejected', self::errorCode($call('POST', 'ai/metadata', ['id' => $bookId, 'metadata' => ['title' => 'Book'], 'prompt' => 'Fill.'])));
        $this->answers[] = ['status' => 402, 'body' => '{"error":{"code":"payment_required","message":"Prepay credits are used up."}}'];
        $this->assertSame('ai_gemini_quota', self::errorCode($call('POST', 'ai/metadata', ['id' => $bookId, 'metadata' => ['title' => 'Book'], 'prompt' => 'Fill.'])));

        // With Google's key alone, Gemini writes, draws and talks.
        $alone = self::body($call('POST', 'ai/key-clear', []))['ai'];
        $this->assertSame(['hasApiKey' => true, 'hasOpenAiKey' => false, 'hasGeminiKey' => true, 'canDraw' => true], $flags($alone));
        $this->assertSame(['gemini', 'gemini', 'gemini'], [$alone['inUse']['textProvider'], $alone['inUse']['imageProvider'], $alone['inUse']['chatProvider']]);
        $this->sent = [];
        $this->answers[] = $interaction([$text((string) json_encode(['brief' => 'Gothic novel.', 'summary' => null]))]);
        $this->assertSame('Gothic novel.', self::body($call('POST', 'ai/cover-brief', ['id' => $bookId, 'metadata' => ['title' => 'Dom Casmurro']]))['brief']);
        $this->assertSame(Gemini::INTERACTIONS, $this->sent[0]['url']);

        $this->assertSame(['hasApiKey' => false, 'hasOpenAiKey' => false, 'hasGeminiKey' => false, 'canDraw' => false],
            $flags(self::body($call('POST', 'ai/key-clear', ['provider' => 'gemini']))['ai']));
    }

    /** The fields of a request in key order, as the order they are sent in does not matter. */
    private static function sortedKeys(array $fields): array
    {
        ksort($fields);
        return $fields;
    }

    private static function answer(array $payload, bool $fenced = false): string
    {
        $text = json_encode($payload, JSON_UNESCAPED_UNICODE);
        return (string) json_encode(['id' => 'resp_1', 'output' => [
            ['type' => 'reasoning', 'content' => [['type' => 'output_text', 'text' => 'thinking']]],
            ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $fenced ? "```json\n$text\n```" : $text]]],
        ]], JSON_UNESCAPED_UNICODE);
    }

    public function testCoversStartWithResearchAboutTheBook(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $this->answers[] = ['status' => 200, 'body' => self::answer(['brief' => "Gothic novel.\nFoggy Cornish coast, 1890s.", 'summary' => 'Romance gótico na costa da Cornualha.'])];
        $first = self::body($call('POST', 'ai/cover-brief', ['id' => $bookId, 'metadata' => ['title' => 'A Test Book', 'authors' => ['Ada Lovelace']], 'uiLanguage' => 'pt-BR']));
        $this->assertSame(['brief' => "Gothic novel.\nFoggy Cornish coast, 1890s.", 'summary' => 'Romance gótico na costa da Cornualha.', 'kept' => false], $first);
        $request = $this->sent[0]['body'];
        // With it, a sentence or two for the person, in the page's language.
        $this->assertTrue(str_ends_with($request['input'][0]['content'][0]['text'], "Write the summary in this language: pt-BR.\n"));
        $this->assertTrue(str_contains($request['instructions'], 'summary is for the reader, in the language asked for'));
        $this->assertSame([['type' => 'web_search']], $request['tools']);
        $this->assertSame('foliore_cover_brief', $request['text']['format']['name']);
        $this->assertTrue(str_starts_with($request['instructions'], "You write the research brief for the art director who will design a book's cover."));
        // The web only for a book the AI does not know well: a well-known one is quicker from what it knows.
        $this->assertTrue(str_contains($request['instructions'], 'When you do, write the brief from what you know and do NOT search the web'));
        $this->assertTrue(str_contains($request['instructions'], 'Search the web only when you are not sure'));
        $this->assertSame('auto', $request['tool_choice'], 'the AI decides whether to search');
        $this->assertTrue(str_contains($request['instructions'], 'Never mention the ending'));
        $this->assertSame('foliore_cover_brief', $request['prompt_cache_key'], 'requests of a kind share a cache key');

        // It is kept with the book: more covers start from it without searching again, whatever else changed.
        $this->sent = [];
        $again = self::body($call('POST', 'ai/cover-brief', ['id' => $bookId, 'metadata' => ['title' => ' a test  BOOK', 'authors' => ['ada lovelace'], 'description' => 'New about.'],
            'uiLanguage' => 'pt-BR']));
        $this->assertSame(['brief' => "Gothic novel.\nFoggy Cornish coast, 1890s.", 'summary' => 'Romance gótico na costa da Cornualha.', 'kept' => true], $again);
        // A page in another language gets the research without it.
        $this->assertSame(['brief' => "Gothic novel.\nFoggy Cornish coast, 1890s.", 'summary' => null, 'kept' => true],
            self::body($call('POST', 'ai/cover-brief', ['id' => $bookId, 'metadata' => ['title' => 'A Test Book', 'authors' => ['Ada Lovelace']], 'uiLanguage' => 'de'])));
        $this->assertSame([], $this->sent);
        // Another title, author or series is another book to research.
        $this->answers[] = ['status' => 200, 'body' => self::answer(['brief' => 'Book two of a saga.'])];
        $this->assertSame('Book two of a saga.', self::body($call('POST', 'ai/cover-brief', ['id' => $bookId,
            'metadata' => ['title' => 'A Test Book', 'authors' => ['Ada Lovelace'], 'seriesName' => 'Saga', 'seriesIndex' => 2]]))['brief']);
        $this->assertSame(1, count($this->sent));
        $this->answers[] = ['status' => 200, 'body' => self::answer(['brief' => '  '])];
        $this->assertSame('ai_request_failed', self::errorCode($call('POST', 'ai/cover-brief', ['id' => $bookId, 'metadata' => ['title' => 'A Test Book']])));

        // A model that does not know the cache key gets the request again without it.
        $this->sent = [];
        array_push($this->answers, ['status' => 400, 'body' => '{"error":{"message":"Unknown parameter: \'prompt_cache_key\'.","code":"unknown_parameter"}}'],
            ['status' => 200, 'body' => self::answer(['brief' => 'Short brief.'])]);
        $this->assertSame('Short brief.', self::body($call('POST', 'ai/cover-brief', ['id' => $bookId, 'metadata' => ['title' => 'Another']]))['brief']);
        $this->assertSame([true, false], array_map(static fn (array $sent): bool => isset($sent['body']['prompt_cache_key']), $this->sent));

        // It goes with the book.
        $this->assertSame(200, $call('POST', 'books/delete', ['ids' => [$bookId]])->status);
        $this->assertSame(0, (int) $app->pdo()->query('SELECT COUNT(*) FROM ai_brief')->fetchColumn());
    }

    public function testTheConversationBesideTheCoversDrawsWhatIsAskedAgain(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $get = fn (string $route, array $query = []) => $this->request($app, 'GET', $route, null, $cookies, [], '203.0.113.7', $query);
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $image = static fn (array $color): array => ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(1024, 1536, $color))]]])];
        $metadata = ['title' => 'O Mapa', 'authors' => ['Ada Lovelace'], 'seriesName' => 'Saga', 'seriesIndex' => 5];
        $this->answers[] = $image([10, 60, 40]);
        $drawn = self::body($call('POST', 'ai/generate-cover', ['id' => $bookId, 'metadata' => $metadata, 'theme' => ['name' => 'Um símbolo', 'idea' => 'One central symbol.']]))['candidate'];
        $this->assertTrue(is_string($drawn['history']), 'a cover says which entry of the history it is');
        $ask = static fn (array $log): array => ['id' => $bookId, 'metadata' => $metadata, 'brief' => 'Sea fantasy.', 'tags' => ['minimal'], 'notes' => 'Dark green.',
            'uiLanguage' => 'pt-BR', 'log' => $log];
        $log = [
            ['kind' => 'covers', 'covers' => [['number' => 1, 'history' => $drawn['history'], 'review' => ['verdict' => 'fix', 'note' => 'Faltou o volume.']]]],
            ['kind' => 'user', 'text' => 'Põe "VOLUME 5" no rodapé.'],
        ];

        // A clear request is drawn again: the answer says which version, what to keep and what to change; a version it doesn't have is a new cover.
        $this->answers[] = ['status' => 200, 'body' => self::answer(['reply' => 'Redesenho a versão 1 com o volume.', 'redraw' => [
            ['from' => 1, 'keep' => 'Dark green field, concentric circles, serif title.', 'change' => 'Set "VOLUME 5" large at the foot.', 'label' => 'volume maior'],
            ['from' => 7, 'keep' => 'Something.', 'change' => 'A new one in blue.', 'label' => 'azul'],
            ['from' => 1, 'keep' => '', 'change' => '  ', 'label' => 'nada'],
        ]])];
        $answer = self::body($call('POST', 'ai/cover-chat', $ask($log)))['answer'];
        $this->assertSame(['reply' => 'Redesenho a versão 1 com o volume.', 'redraw' => [
            ['from' => 1, 'keep' => 'Dark green field, concentric circles, serif title.', 'change' => 'Set "VOLUME 5" large at the foot.', 'label' => 'volume maior', 'current' => false],
            ['from' => 0, 'keep' => '', 'change' => 'A new one in blue.', 'label' => 'azul', 'current' => false],
        ]], $answer);
        $request = $this->sent[1]['body'];
        $this->assertSame(CoverDesign::CHAT_INSTRUCTIONS, $request['instructions']);
        $this->assertSame('foliore_cover_chat', $request['text']['format']['name']);
        $this->assertSame('foliore_cover_chat', $request['prompt_cache_key']);
        $this->assertFalse(isset($request['tools']), 'the research is there already: no web search');
        $this->assertTrue(str_starts_with($request['input'][0]['content'][0]['text'], "The reader's language: pt-BR.\n\nBook:\nTitle: O Mapa\n"));
        foreach (["Series: Saga #5\n", "Research brief about the book:\nSea fantasy.\n", "Style asked for, mixed into one coherent look: minimalist", "Notes from the reader, which come first: Dark green."] as $part) {
            $this->assertTrue(str_contains($request['input'][0]['content'][0]['text'], $part), $part);
        }
        $covers = $request['input'][1]['content'];
        $this->assertSame(['input_text', 'input_image'], array_column($covers, 'type'));
        $this->assertSame("The app drew this cover and showed it to the reader, in this order:\nVersion 1: checked, a problem remains: Faltou o volume.\n", $covers[0]['text']);
        $this->assertSame('low', $covers[1]['detail'], 'the covers go as small previews');
        $preview = (string) base64_decode(substr($covers[1]['image_url'], strlen('data:image/jpeg;base64,')), true);
        $this->assertSame(420, getimagesizefromstring($preview)[0], 'the history\'s thumbnail');
        $this->assertSame(['role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'Põe "VOLUME 5" no rodapé.']]], $request['input'][2]);

        // The cover is drawn again from the start with what to keep and what to change, and the review checks the change.
        $this->sent = [];
        array_push($this->answers, $image([10, 60, 40]), ['status' => 200, 'body' => self::answer(['verdict' => 'ok', 'problems' => [], 'fix' => '', 'note' => 'Volume conferido.'])]);
        $again = self::body($call('POST', 'ai/generate-cover', ['id' => $bookId, 'metadata' => $metadata, 'theme' => ['name' => 'Um símbolo', 'idea' => 'One central symbol.'], 'review' => true, 'uiLanguage' => 'pt-BR',
            'changes' => $answer['redraw'][0]]))['candidate'];
        $this->assertSame('images/generations', substr($this->sent[0]['url'], strlen('https://api.openai.com/v1/')), 'drawn, never edited');
        $this->assertTrue(str_contains($this->sent[0]['body']['prompt'], "The reader saw an earlier drawing of this cover and asked for a change. This is a new drawing from the start.\n"
            . "Keep from the earlier drawing: Dark green field, concentric circles, serif title.\nChange, which comes first: Set \"VOLUME 5\" large at the foot.\n"), $this->sent[0]['body']['prompt']);
        $this->assertTrue(str_contains($this->sent[1]['body']['input'][0]['content'][1]['text'], 'The reader asked for this change, which comes before the rules above; it is a problem only when the cover clearly does not show it: Set "VOLUME 5" large at the foot.'));
        $entry = self::body($get('covers', ['book' => $bookId]))['covers'][0];
        $this->assertSame([$again['history'], 'volume maior'], [$entry['id'], $entry['details']['change']]);
        $this->answers[] = $image([10, 60, 200]);
        self::body($call('POST', 'ai/generate-cover', ['id' => $bookId, 'metadata' => $metadata, 'theme' => ['name' => 'Um símbolo', 'idea' => 'One central symbol.'], 'changes' => $answer['redraw'][1]]));
        $this->assertTrue(str_contains($this->sent[2]['body']['prompt'], "The reader asked for this cover in the conversation, which comes first: A new one in blue.\n"));

        // The next message is sent after everything before it, unchanged: OpenAI reads it from its prompt cache.
        $this->sent = [];
        $next = [...$log, ['kind' => 'assistant', 'text' => $answer['reply'], 'redraw' => $answer['redraw']],
            ['kind' => 'covers', 'covers' => [['number' => 2, 'from' => 1, 'label' => 'volume maior', 'history' => $again['history'], 'review' => $again['review']]]],
            ['kind' => 'user', 'text' => 'Por que serifa?']];
        $this->answers[] = ['status' => 200, 'body' => self::answer(['reply' => 'Combina com o período do livro.', 'redraw' => []])];
        $this->assertSame(['reply' => 'Combina com o período do livro.', 'redraw' => []], self::body($call('POST', 'ai/cover-chat', $ask($next)))['answer']);
        $input = $this->sent[0]['body']['input'];
        $this->assertSame($request['input'], array_slice($input, 0, 3));
        $this->assertSame('assistant', $input[3]['role']);
        $this->assertSame($answer, json_decode($input[3]['content'], true), 'its answer, as it gave it');
        $this->assertTrue(str_contains($input[4]['content'][0]['text'], 'Version 2, drawn again from version 1 (volume maior): checked, nothing wrong found: Volume conferido.'));

        // A conversation ends with the person's message, and a cover of another book is not shown.
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/cover-chat', $ask(array_slice($next, 0, 3)))));
        $other = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Other', 'identifier' => 'urn:uuid:other', 'text' => 'Other text.']));
        $this->sent = [];
        $this->answers[] = ['status' => 200, 'body' => self::answer(['reply' => 'Ok.', 'redraw' => []])];
        self::body($call('POST', 'ai/cover-chat', ['id' => $other] + $ask($log)));
        $this->assertSame(['input_text'], array_column($this->sent[0]['body']['input'][1]['content'], 'type'));
        $this->assertTrue(str_contains($this->sent[0]['body']['input'][1]['content'][0]['text'], '(no preview)'));
        $this->assertTrue(in_array('ai/cover-chat', Jobs::ROUTES, true), 'it waits for OpenAI in the background');
    }

    public function testTheConversationBesideASeriesCoversDrawsSetsOrSomeOfTheirCovers(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $first = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Volume One', 'identifier' => 'urn:uuid:one']));
        $second = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Volume Two', 'identifier' => 'urn:uuid:two', 'text' => 'Another text.']));
        $image = static fn (array $color): array => ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(1024, 1536, $color))]]])];
        $one = ['title' => 'Volume One', 'authors' => ['Ada Lovelace'], 'seriesName' => 'The Saga', 'seriesIndex' => 1, 'description' => '<p>A map is found.</p>'];
        $two = ['title' => 'Volume Two', 'authors' => ['Ada Lovelace'], 'seriesName' => 'The Saga', 'seriesIndex' => 2];
        $this->answers[] = $image([10, 60, 40]);
        $model = self::body($call('POST', 'ai/generate-cover', ['id' => $first, 'metadata' => $one, 'theme' => ['name' => 'Um símbolo', 'idea' => 'One central symbol.']]))['candidate'];
        $this->answers[] = $image([10, 60, 90]);
        $sibling = self::body($call('POST', 'ai/generate-cover', ['id' => $second, 'metadata' => $two, 'theme' => ['name' => 'Um símbolo', 'idea' => 'One central symbol.'],
            'model' => ['book' => $first, 'candidate' => $model['id']]]))['candidate'];
        $ask = static fn (array $log): array => ['books' => [['id' => $first, 'metadata' => $one], ['id' => $second, 'metadata' => $two]],
            'tags' => ['minimal'], 'notes' => 'Dark green.', 'uiLanguage' => 'pt-BR', 'log' => $log];
        $log = [
            ['kind' => 'sets', 'sets' => [['number' => 1, 'covers' => [
                ['book' => 1, 'history' => $model['history'], 'review' => ['verdict' => 'ok', 'note' => 'Tudo certo.']],
                // A cover of another book than the one it says is not shown.
                ['book' => 2, 'history' => $model['history']],
            ]]]],
            ['kind' => 'user', 'text' => 'Conjunto 1 em azul, e no livro 2 o volume maior.'],
        ];

        // A new set for the look, the covers asked for in their set; a set it doesn't have is a new one, and a third new set is too many.
        $this->sent = [];
        $this->answers[] = ['status' => 200, 'body' => self::answer(['reply' => 'Faço um conjunto azul e refaço o livro 2.', 'redraw' => [
            ['set' => 1, 'books' => [], 'keep' => 'Concentric circles, serif title.', 'change' => 'Make the field dark blue.', 'label' => 'azul'],
            ['set' => 1, 'books' => [2, 9, 2], 'keep' => 'The cover as it is.', 'change' => 'Set "VOLUME 2" larger.', 'label' => 'volume maior'],
            ['set' => 5, 'books' => [1], 'keep' => 'Something.', 'change' => 'A new set in red.', 'label' => 'vermelho'],
            ['set' => 0, 'books' => [], 'keep' => '', 'change' => 'A third new set.', 'label' => 'demais'],
        ]])];
        $answer = self::body($call('POST', 'ai/series-cover-chat', $ask($log)))['answer'];
        $this->assertSame(['reply' => 'Faço um conjunto azul e refaço o livro 2.', 'redraw' => [
            ['set' => 1, 'books' => [], 'keep' => 'Concentric circles, serif title.', 'change' => 'Make the field dark blue.', 'label' => 'azul', 'current' => false],
            ['set' => 1, 'books' => [2], 'keep' => 'The cover as it is.', 'change' => 'Set "VOLUME 2" larger.', 'label' => 'volume maior', 'current' => false],
            ['set' => 0, 'books' => [], 'keep' => '', 'change' => 'A new set in red.', 'label' => 'vermelho', 'current' => false],
        ]], $answer);
        $request = $this->sent[0]['body'];
        $this->assertSame(CoverDesign::SERIES_CHAT_INSTRUCTIONS, $request['instructions']);
        $this->assertSame('foliore_series_cover_chat', $request['prompt_cache_key']);
        $context = $request['input'][0]['content'][0]['text'];
        $this->assertTrue(str_starts_with($context, "The reader's language: pt-BR.\n\nThe books of the series, in reading order:\n"
            . "Book 1: Volume One, by Ada Lovelace. Series: The Saga #1. About, spoiler-free: A map is found.\nBook 2: Volume Two, by Ada Lovelace. Series: The Saga #2.\n"), $context);
        $this->assertTrue(str_contains($context, 'Notes from the reader, which come first: Dark green.'));
        $sets = $request['input'][1]['content'];
        $this->assertSame(['input_text', 'input_image'], array_column($sets, 'type'));
        $this->assertSame("The app drew this set and showed it to the reader, with the covers in this order:\nSet 1:\n"
            . "- Book 1: checked, nothing wrong found: Tudo certo.\n- Book 2: not checked. (no preview)\n", $sets[0]['text']);

        // The next message keeps everything before it; the sets drawn again say where they came from.
        $this->sent = [];
        $next = [...$log, ['kind' => 'assistant', 'text' => $answer['reply'], 'redraw' => $answer['redraw']],
            ['kind' => 'sets', 'sets' => [['number' => 2, 'from' => 1, 'label' => 'azul', 'covers' => [
                ['book' => 1, 'history' => $model['history']], ['book' => 2, 'history' => $sibling['history']]]]]],
            ['kind' => 'user', 'text' => 'Gostei.']];
        $this->answers[] = ['status' => 200, 'body' => self::answer(['reply' => 'Que bom.', 'redraw' => []])];
        self::body($call('POST', 'ai/series-cover-chat', $ask($next)));
        $input = $this->sent[0]['body']['input'];
        $this->assertSame($request['input'], array_slice($input, 0, 3));
        $this->assertSame($answer, json_decode($input[3]['content'], true));
        $this->assertTrue(str_starts_with(substr($input[4]['content'][0]['text'], strpos($input[4]['content'][0]['text'], "\n") + 1), "Set 2, drawn again from set 1 (azul):\n"));
        $this->assertSame(['input_text', 'input_image', 'input_image'], array_column($input[4]['content'], 'type'));
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/series-cover-chat', $ask(array_slice($next, 0, 3)))));
        $this->assertTrue(in_array('ai/series-cover-chat', Jobs::ROUTES, true));
    }

    public function testTheCurrentCoverIsMadeBetterWhenNothingAsksForAnotherLook(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $get = fn (string $route, array $query = []) => $this->request($app, 'GET', $route, null, $cookies, [], '203.0.113.7', $query);
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $image = static fn (int $width, int $height): array => ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg($width, $height, [40, 90, 160]))]]])];
        $redraw = static fn (array $more = []): array => ['id' => $bookId, 'metadata' => ['title' => 'One', 'authors' => ['Ada Lovelace']], 'current' => true, 'review' => true] + $more;

        // Asked nothing: the cover as it is, only better; nothing read, nothing looked at, kept as improved.
        $this->answers[] = $image(1024, 1536);
        $answer = self::body($call('POST', 'ai/generate-cover', $redraw()));
        $this->assertSame([true, 1024, 1536, null], [$answer['touchUp'], $answer['candidate']['width'], $answer['candidate']['height'], $answer['candidate']['review']]);
        $this->assertSame(1, count($this->sent));
        $edit = $this->sent[0];
        $this->assertSame('https://api.openai.com/v1/images/edits', $edit['url']);
        $this->assertSame(['1024x1536', 'high', 'high'], [$edit['body']['size'], $edit['body']['quality'], $edit['body']['input_fidelity']]);
        $this->assertSame('image/jpeg', $edit['body']['image']['type'], 'the book\'s cover as it is');
        $this->assertTrue(str_contains($edit['body']['prompt'], 'Keep everything exactly as it is'));
        $this->assertFalse(str_contains($edit['body']['prompt'], 'Change only this') || str_contains($edit['body']['prompt'], 'proportions change'));
        $this->assertSame([['enhanced', false], ['original', true]],
            array_map(static fn (array $cover): array => [$cover['source'], $cover['current']], self::body($get('covers', ['book' => $bookId]))['covers']));

        // A small change in words: the text model reads it as one (with no web search), and the cover keeps its look;
        // a model without input_fidelity is asked again without it.
        array_push($this->answers, ['status' => 200, 'body' => self::answer(['keepLook' => true])],
            ['status' => 400, 'body' => '{"error":{"message":"Unknown parameter: input_fidelity."}}'], $image(1024, 1536));
        $candidate = self::body($call('POST', 'ai/generate-cover', $redraw(['notes' => 'Remove the price sticker.'])))['candidate'];
        $read = $this->sent[1]['body'];
        $this->assertFalse(isset($read['tools']));
        $this->assertSame(AiService::KEEPS_LOOK_INSTRUCTIONS, $read['instructions']);
        $this->assertSame("The reader asks:\nRemove the price sticker.", $read['input'][0]['content'][0]['text']);
        $this->assertTrue(str_starts_with($this->sent[3]['body']['prompt'], AiService::EDIT_INSTRUCTIONS));
        $this->assertTrue(str_contains($this->sent[3]['body']['prompt'], "The change the reader asks for: Remove the price sticker.\n"));
        $this->assertFalse(isset($this->sent[3]['body']['input_fidelity']));
        $this->assertSame(200, $call('POST', 'ai/use-cover', ['id' => $bookId, 'candidate' => $candidate['id']])->status);

        // A change to what the cover shows is made in this cover, in its own style, at high fidelity; it is kept as drawn, not as improved.
        $sent = count($this->sent);
        array_push($this->answers, ['status' => 200, 'body' => self::answer(['keepLook' => true])], $image(1024, 1536));
        $answer = self::body($call('POST', 'ai/generate-cover', $redraw(['notes' => 'Put a lighthouse on the cliff and make it night.'])));
        $this->assertSame([true, null], [$answer['touchUp'], $answer['candidate']['review']]);
        $edit = $this->sent[$sent + 1]['body'];
        $this->assertTrue(str_starts_with($edit['prompt'], AiService::EDIT_INSTRUCTIONS));
        $this->assertTrue(str_contains($edit['prompt'], "The change the reader asks for: Put a lighthouse on the cliff and make it night.\n"));
        $this->assertSame('high', $edit['input_fidelity']);
        $this->assertSame('generated', self::body($get('covers', ['book' => $bookId]))['covers'][0]['source']);

        // What is asked can't be read: the book's cover is kept and changed as asked, never drawn anew.
        array_push($this->answers, ['status' => 400, 'body' => '{"error":{"message":"Bad request."}}'], $image(1024, 1536));
        $this->assertTrue(self::body($call('POST', 'ai/generate-cover', $redraw(['notes' => 'Make the title gold.'])))['touchUp']);
        $this->assertTrue(str_starts_with(end($this->sent)['body']['prompt'], AiService::EDIT_INSTRUCTIONS));

        // Proportions far from its own: recomposed to them.
        $this->answers[] = $image(1248, 1248);
        $this->assertSame(200, $call('POST', 'ai/generate-cover', $redraw(['ratio' => '1:1']))->status);
        $edit = end($this->sent)['body'];
        [$width, $height] = array_map('intval', explode('x', $edit['size']));
        $this->assertTrue($width === $height && $width >= 1024, $edit['size']);
        $this->assertTrue(str_contains($edit['prompt'], 'Only its proportions change: A square 1:1 format'));

        // A style chosen asks for another look, with nothing to read: drawn anew in it, and looked at.
        $sent = count($this->sent);
        array_push($this->answers, $image(1024, 1536), ['status' => 200, 'body' => self::answer(['verdict' => 'ok', 'problems' => [], 'fix' => '', 'note' => 'Certo.'])]);
        $answer = self::body($call('POST', 'ai/generate-cover', $redraw(['tags' => ['watercolour']])));
        $this->assertSame([false, 'ok'], [$answer['touchUp'], $answer['candidate']['review']['verdict']]);
        $this->assertTrue(str_starts_with($this->sent[$sent]['body']['prompt'], CoverDesign::RESTYLE));
        $this->assertSame('low', $this->sent[$sent]['body']['input_fidelity']);
        $this->assertSame([], $this->answers);
        $this->assertFalse(in_array('ai/enhance-cover', Jobs::ROUTES, true));
    }

    public function testCoversChosenFromTheLibraryAreTheSeriesLook(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $ids = [];
        foreach ([['one', 'The Saga', '1', true], ['two', 'the  saga ', '2', true], ['three', 'The Saga', '3', true], ['four', 'The Saga', '4', false], ['other', 'Another', '1', true]] as [$name, $series, $index, $cover]) {
            $ids[$name] = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => $name, 'identifier' => "urn:uuid:$name", 'text' => "Text $name.",
                'cover' => $cover ? self::jpeg(1400, 2100, [10, 20, 30]) : false]));
            $this->assertSame(200, $call('POST', 'books/update', ['id' => $ids[$name], 'metadata' => ['title' => ucfirst($name), 'authors' => ['Ada Lovelace'],
                'seriesName' => $series, 'seriesIndex' => $index]])->status);
        }

        // The other books of the series with a cover, in its order, whatever the case and spaces of its name; then the author's others.
        $covers = self::body($call('POST', 'ai/series-covers', ['ids' => [$ids['three']]]))['covers'];
        $this->assertSame([[$ids['one'], 'One', 1.0, true], [$ids['two'], 'Two', 2.0, true], [$ids['other'], 'Other', 1.0, false]],
            array_map(static fn (array $cover): array => [$cover['id'], $cover['title'], (float) $cover['seriesIndex'], $cover['sameSeries']], $covers));
        $this->assertTrue(is_string($covers[0]['cover']) && is_string($covers[0]['coverFull']));
        $this->assertSame(4, count(self::body($call('POST', 'ai/series-covers', ['ids' => [$ids['four']]]))['covers']), 'a book without a cover is not one');
        $this->assertSame(['One', 'Three', 'Two'], array_column(self::body($call('POST', 'ai/series-covers', ['ids' => [$ids['other']], 'seriesName' => 'Not a series']))['covers'], 'title'),
            'with the series all selected, the author\'s other covers are still there');
        $this->assertSame([], $this->sent, 'listing them asks OpenAI nothing');

        // The plan of a set reads them and keeps their system and numbering.
        $planned = ['concept' => 'C.', 'shelfArc' => 'Arc.', 'typography' => 'Didot caps, top.', 'layout' => 'L.', 'palette' => 'P.', 'technique' => 'T.', 'recurringElement' => 'R.', 'volumeMark' => 'Roman numerals.',
            'covers' => [['bookId' => $ids['three'], 'titleText' => 'Three', 'subtitleText' => '', 'authorText' => 'Ada Lovelace', 'volumeText' => 'III', 'palette' => 'Deep navy.', 'composition' => 'Tight crop.', 'motif' => 'M.', 'scene' => 'S.']]];
        $this->answers[] = ['status' => 200, 'body' => self::answer($planned)];
        $plan = self::body($call('POST', 'ai/cover-plan', ['theme' => ['name' => 'Um símbolo', 'idea' => 'One symbol of each book.'], 'references' => [$ids['one'], $ids['two']],
            'books' => [['id' => $ids['three'], 'metadata' => ['title' => 'Three', 'authors' => ['Ada Lovelace'], 'seriesName' => 'The Saga', 'seriesIndex' => 3]]]]))['plan'];
        $this->assertSame($planned, $plan);
        $content = $this->sent[0]['body']['input'][0]['content'];
        // The covers chosen come first, as the series' other sets start: OpenAI reads them from its cache.
        $this->assertSame(['input_text', 'input_image', 'input_image', 'input_text'], array_column($content, 'type'));
        $this->assertTrue(str_starts_with($content[1]['image_url'], 'data:image/jpeg;base64,'));
        $this->assertSame([1024, 1536], array_slice(getimagesizefromstring(base64_decode(substr($content[1]['image_url'], 23))), 0, 2), 'fitted to the size the AI draws');
        $this->assertTrue(str_starts_with($content[0]['text'], "The attached images are covers the reader already has for other books of this series, chosen as the look every new cover must keep, in this order:\n1. One (#1)\n2. Two (#2)\n"));
        $this->assertTrue(str_contains($content[0]['text'], 'Continue their numbering for the new books'));
        $this->assertTrue(str_contains($content[3]['text'], "Theme of this set: One symbol of each book.\n"));

        // Each cover is drawn from them, as one more volume; a model of the set is then not used.
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(1024, 1536, [20, 20, 20]))]]])];
        $candidate = self::body($call('POST', 'ai/generate-cover', ['id' => $ids['three'], 'metadata' => ['title' => 'Three', 'seriesName' => 'The Saga', 'seriesIndex' => 3],
            'theme' => ['name' => 'O porto', 'idea' => 'The harbour at night.'], 'references' => [$ids['one'], $ids['two']], 'model' => ['book' => $ids['one'], 'candidate' => 'missing']]))['candidate'];
        $this->assertTrue($candidate['fromModel']);
        $edit = $this->sent[1];
        $this->assertSame('https://api.openai.com/v1/images/edits', $edit['url']);
        $this->assertSame(2, count($edit['body']['images']));
        $this->assertSame('high', $edit['body']['input_fidelity']);
        $this->assertTrue(str_starts_with($edit['body']['images'][0]['image_url'], 'data:image/jpeg;base64,'));
        $this->assertTrue(str_contains($edit['body']['prompt'], "Theme of this version, for its motif only (the look comes from the attached covers): The harbour at night.\n"));
        $this->assertTrue(str_contains($edit['body']['prompt'], "chosen as the look this cover must keep:\n1. One (#1)\n2. Two (#2)\nDraw this book's cover as one more volume of that series"));
        $this->assertTrue(str_contains($edit['body']['prompt'], 'continuing their numbering with this book\'s own number'));
        // A cover of one book drawn beside covers of its series is numbered only as they are.
        $this->assertTrue(str_contains($edit['body']['prompt'], "Series: The Saga #3\n"));
        $this->assertTrue(str_contains($edit['body']['prompt'], CoverDesign::VOLUME_NUMBERS_AS_REFERENCES));
        $this->assertFalse(str_contains($edit['body']['prompt'], CoverDesign::VOLUME_NUMBERS_ON));

        // An image model that can't take them draws from the words, and says so.
        $this->answers[] = ['status' => 400, 'body' => '{"error":{"message":"Unknown parameter: input_fidelity."}}'];
        $this->answers[] = ['status' => 400, 'body' => '{"error":{"message":"Invalid images."}}'];
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(1024, 1536, [20, 20, 20]))]]])];
        $words = self::body($call('POST', 'ai/generate-cover', ['id' => $ids['three'], 'metadata' => ['title' => 'Three'], 'references' => [$ids['one']]]))['candidate'];
        $this->assertFalse($words['fromModel']);
        $this->assertFalse(isset($this->sent[3]['body']['input_fidelity']));
        $this->assertSame('https://api.openai.com/v1/images/generations', $this->sent[4]['url']);

        // Without covers chosen, nothing from the library is sent.
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(1024, 1536, [20, 20, 20]))]]])];
        $call('POST', 'ai/generate-cover', ['id' => $ids['three'], 'metadata' => ['title' => 'Three']]);
        $this->assertSame('https://api.openai.com/v1/images/generations', $this->sent[5]['url']);
        $this->assertFalse(str_contains($this->sent[5]['body']['prompt'], 'attached'));

        // Covers chosen of another series by the author give their look, not a number.
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(1024, 1536, [20, 20, 20]))]]])];
        $call('POST', 'ai/generate-cover', ['id' => $ids['three'], 'metadata' => ['title' => 'Three', 'seriesName' => 'The Saga', 'seriesIndex' => 3], 'references' => [$ids['other']]]);
        $prompt = $this->sent[6]['body']['prompt'];
        $this->assertFalse(str_contains($prompt, 'Series: The Saga'));
        $this->assertTrue(str_contains($prompt, CoverDesign::VOLUME_NUMBERS_OFF));
        $this->assertTrue(str_contains($prompt, 'do NOT add any volume number or numeral to the cover'));
    }

    public function testBooksChosenFromTheLibraryAreTheStyleOfTheDetails(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $ids = [];
        $about = '<p>Primeira frase.</p><p>' . str_repeat('O céu ainda está azul. ', 40) . '</p><p>Até amanhã.</p>';
        foreach ([['one', 'The Saga', '1', 'Ada Lovelace', true], ['two', 'the saga', '2', 'Ada Lovelace', false], ['other', 'Another', '1', 'Lovelace, Ada', true],
            ['stranger', null, null, 'Charles Babbage', true], ['gone', 'The Saga', '3', 'Ada Lovelace', true], ['new', null, null, 'Ada Lovelace', false]] as [$name, $series, $index, $author, $cover]) {
            $ids[$name] = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => $name, 'identifier' => "urn:uuid:$name", 'text' => "Text $name.",
                'cover' => $cover ? self::jpeg(600, 900, [10, 20, 30]) : false]));
            $this->assertSame(200, $call('POST', 'books/update', ['id' => $ids[$name], 'metadata' => ['title' => ucfirst($name), 'authors' => [$author],
                'seriesName' => $series, 'seriesIndex' => $index, 'tags' => ['Fantasia'], 'description' => $name === 'two' ? $about : "About $name."]])->status);
        }
        $this->assertSame(200, $call('POST', 'books/trash', ['ids' => [$ids['gone']]])->status);
        $list = static fn (array $books): array => array_map(static fn (array $book): array => [$book['title'], $book['sameSeries']], $books);

        // The author's other books, whatever the order of the name's words, by title; with the series named, its books first in its order.
        $this->assertSame([['One', false], ['Other', false], ['Two', false]], $list(self::body($call('POST', 'ai/series-books', ['ids' => [$ids['new']]]))['books']));
        $books = self::body($call('POST', 'ai/series-books', ['ids' => [$ids['new']], 'seriesName' => 'The Saga']))['books'];
        $this->assertSame([['One', true], ['Two', true], ['Other', false]], $list($books));
        $this->assertSame([null, ['Ada Lovelace']], [$books[1]['cover'], $books[1]['authors']], 'a book without a cover is one');
        $this->assertSame([['Two', true], ['New', false], ['Other', false]], $list(self::body($call('POST', 'ai/series-books', ['ids' => [$ids['one']]]))['books']));
        $this->assertSame([['New', false], ['One', false], ['Other', false], ['Two', false]], $list(self::body($call('POST', 'ai/series-books', ['ids' => [$ids['stranger']], 'authors' => ['ada lovelace']]))['books']),
            'the authors typed in the editor, not saved yet');
        $this->assertSame([], $this->sent, 'listing them asks OpenAI nothing');

        // One book's details follow the books chosen, without the book itself or one in the Trash.
        $filled = ['title' => 'New', 'subtitle' => null, 'authors' => ['Ada Lovelace'], 'sortAuthor' => 'Lovelace, Ada', 'language' => 'pt-BR', 'publisher' => null,
            'publishedDate' => null, 'description' => 'Sobre.', 'tags' => ['Fantasia'], 'isbn' => null, 'seriesName' => 'The Saga', 'seriesIndex' => 4];
        $this->answers[] = ['status' => 200, 'body' => self::answer($filled)];
        $call('POST', 'ai/metadata', ['id' => $ids['new'], 'metadata' => ['title' => 'new'], 'prompt' => 'Fill.', 'references' => [$ids['one'], $ids['new'], $ids['gone'], $ids['two']]]);
        $text = $this->sent[0]['body']['input'][0]['content'][0]['text'];
        $this->assertTrue(str_contains($text, "\n\nBooks already in the reader's library, chosen by the reader as the style to keep"), $text);
        $this->assertTrue(str_contains($text, 'never give it a series it is not in'));
        $this->assertTrue(str_contains($text, "\n- Title: One | Authors: Ada Lovelace | Sort author:  | Series: The Saga #1 | Language: "), $text);
        $this->assertTrue(str_contains($text, "| Tags: Fantasia | About: About one.\n- Title: Two |"));
        $this->assertTrue(str_contains($text, $about), 'a typical style reference includes all its paragraphs, even past 600 characters');
        $this->assertFalse(str_contains($text, 'Title: New |') || str_contains($text, 'Title: Gone'));
        $this->assertSame('book_not_found', self::errorCode($call('POST', 'ai/metadata', ['id' => $ids['new'], 'metadata' => ['title' => 'new'], 'prompt' => 'Fill.', 'references' => ['missing']])));

        // So does a batch's; without books chosen nothing of the library is sent.
        $this->answers[] = ['status' => 200, 'body' => self::answer(['books' => [['id' => $ids['new']] + $filled]])];
        $call('POST', 'ai/metadata-batch', ['ids' => [$ids['new']], 'prompt' => 'Fill.', 'references' => [$ids['other']]]);
        $text = $this->sent[1]['body']['input'][0]['content'][0]['text'];
        $this->assertTrue(str_contains($text, "\n\nBooks already in the reader's library, chosen by the reader as the style to keep"), $text);
        $this->assertTrue(str_contains($text, '- Title: Other | Authors: Lovelace, Ada |'));
        $this->answers[] = ['status' => 200, 'body' => self::answer(['books' => [['id' => $ids['new']] + $filled]])];
        $call('POST', 'ai/metadata-batch', ['ids' => [$ids['new']], 'prompt' => 'Fill.']);
        $this->assertFalse(str_contains($this->sent[2]['body']['input'][0]['content'][0]['text'], 'style to keep'));
    }

    public function testACoverIsLookedAtBeforeItIsShown(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $image = static fn (array $color): array => ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(1024, 1536, $color))]]])];
        $review = fn (string $verdict, string $fix = '', array $problems = []): array => ['status' => 200, 'body' => self::answer(
            ['verdict' => $verdict, 'problems' => $problems, 'fix' => $fix, 'note' => $verdict === 'ok' ? 'Título e autor conferidos.' : 'O nome da autora está errado.'])];
        $ask = static fn (array $extra = []): array => $extra + ['id' => $bookId, 'metadata' => ['title' => 'O Mapa', 'authors' => ['Ada Lovelace']], 'theme' => ['name' => 'Um símbolo', 'idea' => 'One central symbol.'],
            'review' => true, 'uiLanguage' => 'pt-BR'];

        // A cover with a wrong word is drawn again from the start, never edited, with what to get right; and looked at again.
        [$drawn, $again] = [self::jpeg(1024, 1536, [10, 20, 30]), self::jpeg(1024, 1536, [200, 20, 30])];
        array_push($this->answers, ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode($drawn)]]])],
            $review('fix', 'The author line must read "Ada Lovelace", letter by letter.', ['Author reads "Ada Lovelase".']),
            ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode($again)]]])], $review('ok'));
        $candidate = self::body($call('POST', 'ai/generate-cover', $ask()))['candidate'];
        $this->assertSame(['verdict' => 'ok', 'problems' => [], 'note' => 'Título e autor conferidos.', 'corrections' => 1], $candidate['review']);
        $this->assertSame(['images/generations', 'responses', 'images/generations', 'responses'],
            array_map(static fn (array $sent): string => substr($sent['url'], strlen('https://api.openai.com/v1/')), $this->sent));
        $look = $this->sent[1]['body'];
        $this->assertSame('foliore_cover_review', $look['text']['format']['name']);
        $this->assertFalse(isset($look['tools']), 'no web search to look at a picture');
        $this->assertTrue(str_contains($look['instructions'], 'every word on the cover against the words it must carry, letter by letter'));
        $this->assertTrue(str_contains($look['instructions'], 'it is redrawn, never edited'));
        $content = $look['input'][0]['content'];
        $this->assertSame(['input_text', 'input_text', 'input_image'], array_column($content, 'type'));
        $this->assertSame("Write the note in this language: pt-BR.\n", $content[0]['text']);
        $this->assertSame(OpenAi::dataUrl($drawn), $content[2]['image_url'], 'the new cover comes last');
        $this->assertTrue(str_starts_with($content[1]['text'], "Check the last attached image, the new cover of:\nTitle: O Mapa\nSubtitle: \nAuthor(s): Ada Lovelace\nSeries: \n\nThe words it must carry: the title and the author's name exactly as given above; nothing else."), $content[1]['text']);
        $this->assertTrue(str_contains($look['instructions'], 'Look at the last attached image, the new cover'));
        [$first, $second] = [$this->sent[0]['body']['prompt'], $this->sent[2]['body']['prompt']];
        $this->assertFalse(str_contains($first, 'An earlier attempt'));
        $this->assertSame($first . "\nAn earlier attempt at this cover had problems. Draw it again from the start and get these right:\nThe author line must read \"Ada Lovelace\", letter by letter.\n", $second);
        $this->assertSame(OpenAi::dataUrl($again), $this->sent[3]['body']['input'][0]['content'][2]['image_url'], 'the new drawing is looked at again');
        $this->assertSame(array_slice($content, 0, 2), array_slice($this->sent[3]['body']['input'][0]['content'], 0, 2), 'what comes before it is the same, for the cache');

        // Two new drawings at most; then the cover is shown with what is still wrong.
        $this->sent = [];
        array_push($this->answers, $image([10, 20, 30]), $review('fix', 'Fix the author.'), $image([20, 20, 30]), $review('fix', 'Fix the author.'),
            $image([30, 20, 30]), $review('fix', 'Fix the author.', ['Author still misspelled.']));
        $candidate = self::body($call('POST', 'ai/generate-cover', $ask()))['candidate'];
        $this->assertSame(['fix', ['Author still misspelled.'], 'O nome da autora está errado.', 2],
            [$candidate['review']['verdict'], $candidate['review']['problems'], $candidate['review']['note'], $candidate['review']['corrections']]);
        $this->assertSame(6, count($this->sent));

        // A review that fails shows the cover unchecked; one after a new drawing says only that it was drawn again.
        $this->sent = [];
        array_push($this->answers, $image([10, 20, 30]), ['status' => 500, 'body' => '{"error":{"message":"Busy."}}']);
        $this->assertSame(null, self::body($call('POST', 'ai/generate-cover', $ask()))['candidate']['review']);
        array_push($this->answers, $image([10, 20, 30]), $review('fix', 'Fix the author.'), $image([20, 20, 30]), ['status' => 500, 'body' => '{"error":{"message":"Busy."}}']);
        $this->assertSame(['verdict' => 'unchecked', 'problems' => [], 'note' => '', 'corrections' => 1], self::body($call('POST', 'ai/generate-cover', $ask()))['candidate']['review']);

        // A set's cover is looked at beside the covers it must look like, and with the words of the plan.
        $other = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'One', 'identifier' => 'urn:uuid:one', 'text' => 'Text one.', 'cover' => self::jpeg(600, 900, [1, 2, 3])]));
        $this->assertSame(200, $call('POST', 'books/update', ['id' => $other, 'metadata' => ['title' => 'One', 'authors' => ['Ada Lovelace'], 'seriesName' => 'Saga', 'seriesIndex' => '1']])->status);
        $plan = ['concept' => 'C.', 'typography' => 'Didot caps.', 'layout' => 'L.', 'palette' => 'P.', 'technique' => 'T.', 'recurringElement' => 'R.', 'volumeMark' => 'II',
            'covers' => [['bookId' => $bookId, 'titleText' => 'O MAPA', 'subtitleText' => '', 'authorText' => 'ADA LOVELACE', 'volumeText' => 'II', 'motif' => 'M.']]];
        $this->sent = [];
        array_push($this->answers, $image([10, 20, 30]), $review('ok'));
        self::body($call('POST', 'ai/generate-cover', $ask(['references' => [$other], 'plan' => $plan,
            'metadata' => ['title' => 'O Mapa', 'authors' => ['Ada Lovelace'], 'seriesName' => 'Saga', 'seriesIndex' => 2]])));
        $content = $this->sent[1]['body']['input'][0]['content'];
        // What the set's covers share comes first: the cover it looks like and the plan; the book and its new cover last.
        $this->assertSame(['input_text', 'input_image', 'input_text', 'input_image'], array_column($content, 'type'));
        $this->assertTrue(str_contains($content[0]['text'], "The next attached image is a cover of the same series, for its visual system only (do not expect their words or motifs):\n1. One (#1), a cover the reader chose from the library as the series' look\n\nThe plan of this set's covers"), $content[0]['text']);
        $this->assertTrue(str_contains($content[0]['text'], "Typography, identical on every cover: Didot caps.\n"));
        $this->assertFalse(str_contains($content[0]['text'], 'O MAPA'), 'this cover\'s words are not shared');
        $this->assertTrue(str_contains($content[2]['text'], "Series: Saga #2\n\nThis cover, exactly as planned:\nTitle as set: O MAPA\n"), $content[2]['text']);

        // Without being asked, as from an older page, nothing looks at it.
        $this->sent = [];
        $this->answers[] = $image([10, 20, 30]);
        $this->assertSame(null, self::body($call('POST', 'ai/generate-cover', $ask(['review' => false])))['candidate']['review']);
        $this->assertSame(1, count($this->sent));
    }

    public function testEveryCoverABookHadIsKept(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $get = fn (string $route, array $query = []) => $this->request($app, 'GET', $route, null, $cookies, [], '203.0.113.7', $query);
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $other = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Other', 'identifier' => 'urn:uuid:other', 'text' => 'Other text.']));
        $history = fn (?string $book = null): array => self::body($get('covers', $book === null ? [] : ['book' => $book]));
        $sources = static fn (array $list): array => array_map(static fn (array $cover): array => [$cover['source'], $cover['current']], $list['covers']);
        $blobs = static fn (): int => (int) $app->pdo()->query('SELECT COUNT(*) FROM blob')->fetchColumn();

        // The EPUB's own cover starts the history, as the book's cover.
        $first = $history($bookId);
        $this->assertSame([['original', true]], $sources($first));
        $this->assertSame([$bookId], array_column($first['books'], 'id'));
        $this->assertSame([600, 900], [$first['covers'][0]['width'], $first['covers'][0]['height']]);
        $this->assertTrue($first['covers'][0]['bytes'] > 0 && $first['bytes'] === $first['covers'][0]['bytes']);
        $this->assertSame(2, count($history()['covers']), 'every book\'s, with the books they belong to');
        $this->assertSame(2, count($history()['books']));
        $original = $first['covers'][0]['id'];

        // A cover sent from the computer joins it; the one before stays.
        $this->now += 10;
        $this->assertSame(200, $this->rawRequest($app, 'POST', ['api' => 'books/cover', 'id' => $bookId], self::jpeg(800, 1200, [200, 0, 0]), $cookies, $csrf)->status);
        $this->assertSame([['uploaded', true], ['original', false]], $sources($history($bookId)));

        // Every cover the AI draws is kept at once, used or not, and using one adds nothing.
        $this->now += 10;
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(1024, 1536, [10, 20, 30]))]]])];
        $candidate = self::body($call('POST', 'ai/generate-cover', ['id' => $bookId, 'metadata' => ['title' => 'A Test Book'], 'theme' => ['name' => 'Um símbolo', 'idea' => 'One symbol.']]))['candidate'];
        $list = $history($bookId);
        $this->assertSame([['generated', false], ['uploaded', true], ['original', false]], $sources($list));
        $this->assertSame(['theme' => 'Um símbolo'], $list['covers'][0]['details']);
        $before = $blobs();
        $book = self::body($call('POST', 'ai/use-cover', ['id' => $bookId, 'candidate' => $candidate['id']]))['book'];
        $this->assertSame([['generated', true], ['uploaded', false], ['original', false]], $sources($history($bookId)));
        $this->assertSame($before, $blobs(), 'the book\'s cover shares the history\'s blobs');
        $generated = $list['covers'][0]['id'];

        // A cover of the history is the book's cover again; the EPUB's own counts as recovered.
        $used = self::body($call('POST', 'covers/use', ['id' => $original]))['book'];
        $this->assertSame([['generated', false], ['uploaded', false], ['original', true]], $sources($history($bookId)));
        $this->assertTrue($used['coverFull'] !== $book['coverFull']);
        $changes = (new Books($app->pdo()))->changes($bookId);
        $this->assertSame('{"type":"cover_recovered"', substr((string) end($changes), 0, 25));
        $this->assertSame(404, $call('POST', 'covers/use', ['id' => str_repeat('0', 32)])->status);

        // Its pictures, small or whole, and one to save.
        $thumb = $get('covers/image', ['id' => $generated]);
        $full = $get('covers/image', ['id' => $generated, 'size' => 'full']);
        $this->assertSame(['image/jpeg', 'image/jpeg'], [$thumb->headers['Content-Type'], $full->headers['Content-Type']]);
        $this->assertSame([1024, 1536], array_slice(getimagesizefromstring($full->body), 0, 2));
        $this->assertTrue(strlen($thumb->body) < strlen($full->body));
        $download = $get('covers/image', ['id' => $generated, 'download' => '1']);
        $this->assertTrue(str_contains($download->headers['Content-Disposition'], "filename*=UTF-8''A%20Test%20Book%20-%20" . substr($generated, 0, 6) . '.jpg'), $download->headers['Content-Disposition']);
        $this->assertSame(404, $get('covers/image', ['id' => 'nope'])->status);

        // Deleting keeps the cover in use, and lets the others' files go.
        $uploaded = $history($bookId)['covers'][1]['id'];
        $before = $blobs();
        $this->assertSame(['deleted' => 2, 'inUse' => 1], self::body($call('POST', 'covers/delete', ['ids' => [$generated, $uploaded, $original, 'nope', $generated]])));
        $this->assertSame([['original', true]], $sources($history($bookId)));
        $this->assertSame($before - 4, $blobs());
        $this->assertSame(400, $call('POST', 'covers/delete', ['ids' => []])->status);

        // A book whose EPUB cover is not in the history gets it back from the EPUB, once, without changing its cover.
        $this->now += 10;
        $this->assertSame(200, $this->rawRequest($app, 'POST', ['api' => 'books/cover', 'id' => $other], self::jpeg(800, 1200, [0, 200, 0]), $cookies, $csrf)->status);
        $epubOwn = array_values(array_filter($history($other)['covers'], static fn (array $cover): bool => $cover['source'] === 'original'))[0]['id'];
        $this->assertSame(['deleted' => 1, 'inUse' => 0], self::body($call('POST', 'covers/delete', ['ids' => [$epubOwn]])));
        $kept = self::body($call('POST', 'covers/original', ['book' => $other]))['cover'];
        $this->assertSame('original', $kept['source']);
        $this->assertSame([['original', false], ['uploaded', true]], $sources($history($other)));
        $this->assertSame($kept['id'], self::body($call('POST', 'covers/original', ['book' => $other]))['cover']['id']);
        // "Cover from the EPUB" uses it.
        $this->assertSame(200, $call('POST', 'books/recover-cover', ['id' => $other])->status);
        $this->assertSame([['original', true], ['uploaded', false]], $sources($history($other)));

        // A cover set before the history began joins it when the history is shown.
        $app->pdo()->exec("DELETE FROM cover_history WHERE book_id = '$other'");
        $this->assertSame([['library', true]], $sources($history($other)));

        // A book in the Trash is left out of every book's history; one deleted for good takes its covers.
        $this->assertSame(200, $call('POST', 'books/trash', ['ids' => [$other]])->status);
        $this->assertSame([$bookId], array_column($history()['books'], 'id'));
        $this->assertSame(200, $call('POST', 'trash/empty', [])->status);
        $this->assertSame(0, (int) $app->pdo()->query("SELECT COUNT(*) FROM cover_history WHERE book_id = '$other'")->fetchColumn());
        $this->assertSame('book_not_found', self::errorCode($get('covers', ['book' => $other])));
    }

    public function testACoverIsImprovedAtTheResolutionChosen(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $redraw = static fn (string $scale): array => ['id' => $bookId, 'metadata' => ['title' => 'One'], 'current' => true, 'scale' => $scale];
        // The cover is 600 × 900, smaller than the standard size; the newest image model (gpt-image-2.6) draws any size.
        $sizes = self::body($call('POST', 'ai/enhance-sizes', ['id' => $bookId]));
        $this->assertSame(['width' => 600, 'height' => 900], $sizes['cover']);
        $this->assertSame([['1', 1024, 1536, 'standard'], ['1.5', 1536, 2304, null], ['2', 2048, 3072, null]],
            array_map(static fn (array $size): array => [$size['scale'], $size['width'], $size['height'], $size['kind']], $sizes['sizes']));
        $this->assertSame([], $this->sent, 'asking the sizes asks OpenAI nothing');
        // In proportions far from its own, those it is redrawn in.
        $square = self::body($call('POST', 'ai/enhance-sizes', ['id' => $bookId, 'ratio' => '1:1']))['sizes'];
        $this->assertSame([true, true, true], array_map(static fn (array $size): bool => $size['width'] === $size['height'], $square));
        $this->assertTrue($square[0]['width'] >= 1024 && $square[2]['width'] > $square[1]['width'] && $square[1]['width'] > $square[0]['width']);
        $this->assertSame($sizes['sizes'], self::body($call('POST', 'ai/enhance-sizes', ['id' => $bookId, 'ratio' => '5:8']))['sizes'], 'close to its own: its own');

        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(2048, 3072, [40, 90, 160]))]]])];
        $candidate = self::body($call('POST', 'ai/generate-cover', $redraw('2')))['candidate'];
        $this->assertSame([2048, 3072], [$candidate['width'], $candidate['height']]);
        $edit = $this->sent[0]['body'];
        $this->assertSame(['2048x3072', 'jpeg', '95'], [$edit['size'], $edit['output_format'], $edit['output_compression']]);

        // The library keeps it at that size.
        $book = self::body($call('POST', 'ai/use-cover', ['id' => $bookId, 'candidate' => $candidate['id']]))['book'];
        $this->assertSame(['width' => 2048, 'height' => 3072], self::body($call('POST', 'ai/enhance-sizes', ['id' => $bookId]))['cover']);
        $this->assertTrue(isset($book['id']));

        // A model before GPT Image 2 draws only its own sizes, and a scale it can't draw is drawn at the cover's own.
        $this->assertSame(200, $call('POST', 'ai/models', ['imageModel' => 'gpt-image-1.5'])->status);
        $sizes = self::body($call('POST', 'ai/enhance-sizes', ['id' => $bookId]))['sizes'];
        $this->assertSame([['1', 1024, 1536, null], ['1.5', null, null, 'model'], ['2', null, null, 'model']],
            array_map(static fn (array $size): array => [$size['scale'], $size['width'], $size['height'], $size['unavailable']], $sizes));
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(1024, 1536, [40, 90, 160]))]]])];
        $this->assertSame(200, $call('POST', 'ai/generate-cover', $redraw('1.5'))->status);
        $this->assertSame('1024x1536', $this->sent[1]['body']['size']);
        $this->assertFalse(isset($this->sent[1]['body']['output_format']), 'the standard size comes as the model draws it');
    }

    public function testImproveSizesFollowTheImageApisLimits(): void
    {
        $sizes = static fn (int $width, int $height, bool $anySize): array => array_map(
            static fn (array $size): string => $size['width'] === null ? $size['unavailable'] : $size['width'] . 'x' . $size['height'] . ($size['kind'] === null ? '' : ' ' . $size['kind']),
            ImageSizes::enhance($width, $height, $anySize),
        );
        $this->assertSame(['1408x2112 same', '2096x3152', 'limit'], $sizes(1400, 2100, true));
        $this->assertSame(['1024x1536 same', '1536x2304', '2048x3072'], $sizes(1024, 1536, true));
        $this->assertSame(['1200x1600 same', '1808x2400', '2400x3200'], $sizes(1200, 1600, true));
        $this->assertSame(['2352x3520 largest', 'limit', 'limit'], $sizes(2560, 3840, true));
        $this->assertSame(['1024x1536 standard', 'model', 'model'], $sizes(1400, 2100, false));
        $this->assertSame(['1024x1536 same', 'model', 'model'], $sizes(1024, 1536, false));
        foreach ([[1400, 2100], [1200, 1600], [700, 1100], [2560, 3840], [1000, 3200]] as [$width, $height]) {
            foreach (ImageSizes::enhance($width, $height, true) as $size) {
                if ($size['width'] !== null) {
                    $this->assertSame(0, $size['width'] % 16 + $size['height'] % 16, "$width x $height");
                    $this->assertTrue(max($size['width'], $size['height']) <= 3840 && $size['width'] * $size['height'] <= 8_294_400, "$width x $height");
                }
            }
        }
        $this->assertTrue(AiModels::anySize('gpt-image-2') && AiModels::anySize('gpt-image-2.6-flare'));
        $this->assertFalse(AiModels::anySize('gpt-image-1.5') || AiModels::anySize('gpt-image-1-mini') || AiModels::anySize('gpt-6'));
    }

    public function testCoversAreDrawnInTheProportionsChosen(): void
    {
        // About the standard portrait's pixels, in sizes the image API takes; the older models draw only 2:3 and 1:1.
        $this->assertSame([[992, 1584, '5:8'], [1024, 1536, '2:3'], [1088, 1456, '3:4'], [1248, 1248, '1:1']],
            array_map(static fn (string $ratio): array => ImageSizes::cover($ratio, true), array_keys(CoverDesign::RATIOS)));
        $this->assertSame([[1024, 1536, '2:3'], [1024, 1536, '2:3'], [1024, 1536, '2:3'], [1024, 1024, '1:1']],
            array_map(static fn (string $ratio): array => ImageSizes::cover($ratio, false), array_keys(CoverDesign::RATIOS)));
        $this->assertSame(['2:3', '2:3', '3:4'], [CoverDesign::ratio('9:16'), CoverDesign::ratio(null), CoverDesign::ratio('3:4')]);

        [$app, $cookies, $csrf, $call] = $this->withKey();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $draft = ['title' => 'Book', 'authors' => ['Ada Lovelace']];
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(496, 792, [90, 30, 30]))]]])];
        $this->assertTrue(self::body($call('POST', 'ai/generate-cover', ['id' => $bookId, 'metadata' => $draft, 'style' => 'Quiet.', 'ratio' => '5:8']))['candidate'] !== null);
        $this->assertSame('992x1584', $this->sent[0]['body']['size']);
        $this->assertTrue(str_contains($this->sent[0]['body']['prompt'], "\nA strict 5:8 vertical ratio, the cover filling the whole image."));

        // A square cover is a cover too when it is drawn.
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(624, 624, [30, 90, 30]))]]])];
        $this->assertTrue(self::body($call('POST', 'ai/generate-cover', ['id' => $bookId, 'metadata' => $draft, 'style' => 'Quiet.', 'ratio' => '1:1']))['candidate'] !== null);
        $this->assertSame('1248x1248', $this->sent[1]['body']['size']);
        $this->assertTrue(str_contains($this->sent[1]['body']['prompt'], "\nA square 1:1 format, the cover filling the whole image."));

        // A model before GPT Image 2 draws 2:3 when asked for 5:8, and the page knows it can't draw any size.
        $this->assertFalse(self::body($call('POST', 'ai/models', ['imageModel' => 'gpt-image-1.5']))['ai']['imageAnySize']);
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(512, 768, [30, 30, 90]))]]])];
        $this->assertSame(200, $call('POST', 'ai/generate-cover', ['id' => $bookId, 'metadata' => $draft, 'style' => 'Quiet.', 'ratio' => '5:8'])->status);
        $this->assertSame('1024x1536', $this->sent[2]['body']['size']);
        $this->assertTrue(str_contains($this->sent[2]['body']['prompt'], "\nA strict 2:3 vertical ratio, the cover filling the whole image."));
    }

    public function testModelsComeFromTheKeysList(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $this->listed[] = ['id' => 'gpt-6-2026-09-01', 'created' => 6];
        $this->listed[] = ['id' => 'gpt-4.1', 'created' => 0];
        $this->listed[] = ['id' => 'gpt-realtime', 'created' => 7];
        $this->listed[] = ['id' => 'dall-e-3', 'created' => 0];

        // Settings list the text and image models, newest family first, without snapshots or other kinds.
        $listed = self::body($call('GET', 'ai/models'));
        $this->assertSame(['gpt-6', 'gpt-6-mini', 'gpt-5.5', 'gpt-4.1'], array_column($listed['models']['text'], 'id'));
        $this->assertSame([true, true, true, false], array_column($listed['models']['text'], 'reasoning'));
        $this->assertSame(['gpt-image-2.6', 'gpt-image-1.5'], array_column($listed['models']['image'], 'id'));
        $this->assertSame(['gpt-realtime'], array_column($listed['models']['voice'], 'id'), 'the voice conversation\'s models');
        $this->assertSame(['text' => 'gpt-6', 'image' => 'gpt-image-2.6', 'voice' => 'gpt-realtime', 'claude' => null,
            'gemini' => null, 'geminiImage' => null, 'geminiVoice' => null], $listed['models']['newest']);
        $this->assertSame([], $listed['models']['claude'], 'no Anthropic key, no Claude models');
        $this->assertSame([], $listed['models']['failed']);
        $this->assertSame(['text' => 'gpt-6', 'textProvider' => 'openai', 'image' => 'gpt-image-2.6', 'imageProvider' => 'openai', 'reasoning' => true,
            'metadata' => 'gpt-6', 'metadataProvider' => 'openai', 'metadataReasoning' => true, 'chat' => 'gpt-6', 'chatProvider' => 'openai',
            'chatReasoning' => true, 'voice' => 'gpt-realtime', 'voiceProvider' => 'openai', 'voiceName' => 'marin'], $listed['ai']['inUse']);
        $this->assertSame(['medium', 'medium', 'low', '', 'marin'],
            [$listed['ai']['textEffort'], $listed['ai']['metadataEffort'], $listed['ai']['chatEffort'], $listed['ai']['voiceLanguage'], $listed['ai']['voice']]);

        // A request uses the list kept for a day, without asking for it again.
        $listings = $this->listings;
        $fill = fn () => $call('POST', 'ai/metadata', ['id' => $bookId, 'metadata' => ['title' => 'Book'], 'prompt' => 'Fill.']);
        $this->answers[] = ['status' => 200, 'body' => self::answer(self::emptyMetadata())];
        $this->assertSame(200, $fill()->status);
        $this->assertSame($listings, $this->listings);

        // The chosen model and effort, and the chosen image quality.
        $saved = self::body($call('POST', 'ai/models', ['textModel' => 'gpt-5.5', 'textEffort' => 'high', 'imageModel' => 'gpt-image-1.5', 'imageQuality' => 'high']))['ai'];
        $this->assertSame(['gpt-5.5', 'high', 'gpt-image-1.5', 'high'],
            [$saved['textModel'], $saved['textEffort'], $saved['imageModel'], $saved['imageQuality']]);
        $this->answers[] = ['status' => 200, 'body' => self::answer(self::emptyMetadata())];
        $fill();
        $request = $this->sent[array_key_last($this->sent)]['body'];
        $this->assertSame(['gpt-5.5', ['effort' => 'high']], [$request['model'], $request['reasoning']]);
        $this->answers[] = ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(400, 600, [10, 20, 30]))]]])];
        $this->assertSame(200, $call('POST', 'ai/generate-cover', ['id' => $bookId, 'metadata' => ['title' => 'Book'], 'prompt' => 'Draw.', 'style' => 'Quiet.'])->status);
        $image = $this->sent[array_key_last($this->sent)]['body'];
        $this->assertSame(['gpt-image-1.5', 'high'], [$image['model'], $image['quality']]);

        // A model without a reasoning effort gets none.
        $this->assertSame(200, $call('POST', 'ai/models', ['textModel' => 'gpt-4.1'])->status);
        $this->answers[] = ['status' => 200, 'body' => self::answer(self::emptyMetadata())];
        $fill();
        $request = $this->sent[array_key_last($this->sent)]['body'];
        $this->assertSame('gpt-4.1', $request['model']);
        $this->assertFalse(isset($request['reasoning']));

        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/models', ['textEffort' => 'extreme'])));
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/models', ['textModel' => 'gpt 6; drop'])));

        // Each use has its own model and effort: the book's details keep the covers' choice until they have one of their own.
        $saved = self::body($call('POST', 'ai/models', ['textModel' => 'gpt-5.5']))['ai'];
        $this->assertSame(['gpt-5.5', 'high'], [$saved['metadataModel'], $saved['metadataEffort']]);
        $saved = self::body($call('POST', 'ai/models', ['metadataModel' => 'gpt-6-mini', 'metadataEffort' => 'low', 'chatModel' => 'gpt-5.5', 'chatEffort' => 'medium']))['ai'];
        $this->assertSame(['gpt-5.5', 'high', 'gpt-6-mini', 'low', 'gpt-5.5', 'medium'],
            [$saved['textModel'], $saved['textEffort'], $saved['metadataModel'], $saved['metadataEffort'], $saved['chatModel'], $saved['chatEffort']]);
        $this->answers[] = ['status' => 200, 'body' => self::answer(self::emptyMetadata())];
        $fill();
        $request = $this->sent[array_key_last($this->sent)]['body'];
        $this->assertSame(['gpt-6-mini', ['effort' => 'low']], [$request['model'], $request['reasoning']], 'the details\' own');
        $this->answers[] = ['status' => 200, 'body' => self::answer(['brief' => 'A brief.'])];
        $this->assertSame(200, $call('POST', 'ai/cover-brief', ['id' => $bookId, 'metadata' => ['title' => 'Book']])->status);
        $request = $this->sent[array_key_last($this->sent)]['body'];
        $this->assertSame(['gpt-5.5', ['effort' => 'high']], [$request['model'], $request['reasoning']], 'the covers\'');
        // "The newest" for the details stays the newest, not the covers' choice.
        $this->assertSame(null, self::body($call('POST', 'ai/models', ['metadataModel' => '']))['ai']['metadataModel']);
        $this->answers[] = ['status' => 200, 'body' => self::answer(self::emptyMetadata())];
        $fill();
        $this->assertSame('gpt-6', $this->sent[array_key_last($this->sent)]['body']['model']);

        // The voice conversation: its model, the language it speaks (the page's by default, the book's, or another) and its voice.
        $saved = self::body($call('POST', 'ai/models', ['voiceModel' => 'gpt-realtime', 'voiceLanguage' => 'pt-BR', 'voice' => 'cedar']))['ai'];
        $this->assertSame(['gpt-realtime', 'pt-BR', 'cedar'], [$saved['voiceModel'], $saved['voiceLanguage'], $saved['voice']]);
        $this->assertSame('book', self::body($call('POST', 'ai/models', ['voiceLanguage' => 'book']))['ai']['voiceLanguage']);
        $this->assertSame('', self::body($call('POST', 'ai/models', ['voiceLanguage' => '']))['ai']['voiceLanguage']);
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/models', ['voice' => 'robot'])));
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/models', ['voiceLanguage' => 'português'])));
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'ai/models', ['chatEffort' => 'max'])));

        // Back to the newest; a key that can't list its models uses the last list, or what Foliore knows.
        $this->assertSame(null, self::body($call('POST', 'ai/models', ['textModel' => '', 'imageModel' => null]))['ai']['textModel']);
        $this->listed = 403;
        $this->now += 2 * 86400;
        $this->answers[] = ['status' => 200, 'body' => self::answer(self::emptyMetadata())];
        $fill();
        $this->assertSame('gpt-6', $this->sent[array_key_last($this->sent)]['body']['model']);
        $this->assertSame('ai_request_failed', self::errorCode($call('GET', 'ai/models')));
        $call('POST', 'ai/key', ['apiKey' => 'sk-other-0123456789']);
        $this->answers[] = ['status' => 200, 'body' => self::answer(self::emptyMetadata())];
        $fill();
        $this->assertSame('gpt-5.5', $this->sent[array_key_last($this->sent)]['body']['model'], 'the fallback');
    }

    public function testAboutUsesTheEditorialBriefAndThePassageForToneOnly(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $voice = str_repeat('The river kept its own counsel, and the town learned to keep it too. ', 12);
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub(['text' => $voice]));
        $this->answers[] = ['status' => 200, 'body' => self::answer(self::emptyMetadata())];
        $this->assertSame(200, $call('POST', 'ai/metadata', ['id' => $bookId, 'metadata' => ['title' => 'Book'], 'prompt' => 'Fill.'])->status);
        $request = $this->sent[0]['body'];
        $text = $request['input'][0]['content'][0]['text'];
        $this->assertTrue(str_contains($text, "Passage from the middle of the book, for tone and cadence only"));
        $this->assertTrue(str_contains($text, 'The river kept its own counsel'));
        $instructions = $request['instructions'];
        $this->assertTrue(str_contains($instructions, MetadataStandard::ABOUT_INSTRUCTIONS));
        $this->assertTrue(str_contains($instructions, 'original jacket copy'));
        $this->assertTrue(str_contains($instructions, 'For nonfiction') && str_contains($instructions, 'For a collection'));
        $this->assertTrue(str_contains($instructions, 'spoiler-free'));
        $this->assertTrue(str_contains($instructions, 'Never tell, quote or hint at its events'));

        // A book with too little text sends none.
        $short = $this->upload($app, $cookies, $csrf, $this->makeEpub(['file' => 'short.epub', 'identifier' => 'urn:uuid:22222222-1234-4123-8123-123456789abc']));
        $this->answers[] = ['status' => 200, 'body' => self::answer(self::emptyMetadata())];
        $call('POST', 'ai/metadata', ['id' => $short, 'metadata' => ['title' => 'Book'], 'prompt' => 'Fill.']);
        $this->assertFalse(str_contains($this->sent[1]['body']['input'][0]['content'][0]['text'], 'Passage from the middle'));

        // In a batch too, with the person's notes after the prompt.
        $this->answers[] = ['status' => 200, 'body' => self::answer(['books' => [['id' => $bookId] + self::emptyMetadata()]])];
        $call('POST', 'ai/metadata-batch', ['ids' => [$bookId], 'prompt' => 'Fill.', 'notes' => '  Tags in Portuguese.  ']);
        $text = $this->sent[2]['body']['input'][0]['content'][0]['text'];
        $this->assertTrue(str_contains($this->sent[2]['body']['instructions'], MetadataStandard::ABOUT_INSTRUCTIONS));
        $this->assertTrue(str_contains($text, 'The river kept its own counsel'), 'the passage reaches a batch');
        $this->assertTrue(str_starts_with($text, "Fill.\n\nNotes from the reader, which come first: Tags in Portuguese.\n"));
    }

    private static function emptyMetadata(): array
    {
        return ['title' => 'Book', 'subtitle' => null, 'authors' => [], 'sortAuthor' => null, 'language' => null, 'publisher' => null,
            'publishedDate' => null, 'description' => null, 'tags' => [], 'isbn' => null, 'seriesName' => null, 'seriesIndex' => null];
    }

    public function testAboutIsSimpleSafeHtml(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $this->answers[] = ['status' => 200, 'body' => self::answer(['description' => '<p class="blurb" onclick="x()">Aboard the <em>Discovery</em>, '
            . '<strong>HAL</strong> &amp; the crew <a href="javascript:x()">head out</a>.<script>alert(1)</script></p><p> </p>'] + self::emptyMetadata())];
        $preview = self::body($call('POST', 'ai/metadata', ['id' => $bookId, 'metadata' => ['title' => 'Book'], 'prompt' => 'Fill.']))['preview'];
        $this->assertSame('<p>Aboard the <em>Discovery</em>, <strong>HAL</strong> &amp; the crew head out.</p>', $preview['description']);
        $this->assertTrue(str_contains($this->sent[0]['body']['instructions'], 'Write it as simple HTML'));

        $this->assertSame('Plain text & no markup.', AboutHtml::clean(' Plain text & no markup. '));
        $this->assertSame('<p>Title</p><p>One</p><p>Two <i>too</i><br>and more</p>',
            AboutHtml::clean('<div><h2>Title</h2><ul><li>One</li><li>Two <i>too</i><br/> and more</li></ul></div>'));
        $this->assertSame('Only text', AboutHtml::clean('<img src=x onerror=alert(1)>Only text<iframe src="x"></iframe>'));
        $this->assertSame(null, AboutHtml::clean('<p> </p>'));
        $this->assertSame(null, AboutHtml::clean(null));
    }

    public function testAiRequestsRunInTheBackgroundAndThePageFollowsThem(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $background = $csrf + [Jobs::HEADER => '1'];
        $ask = ['id' => $bookId, 'metadata' => ['title' => 'Dom Casmurro'], 'prompt' => 'A secret prompt about Bentinho.'];
        $fill = ['title' => 'Dom Casmurro', 'subtitle' => null, 'authors' => ['Machado de Assis'], 'sortAuthor' => null, 'language' => 'pt',
            'publisher' => null, 'publishedDate' => null, 'description' => null, 'tags' => [], 'isbn' => null, 'seriesName' => null, 'seriesIndex' => null];

        // In a separate process: the request is answered with the job, and the job's answer is the request's own.
        $worker = new App($this->root, fn (): int => $this->now);
        $worker->openAiPost = $app->openAiPost;
        $app->jobProcess = fn (string $id, string $token): bool => (new Jobs($worker))->work($id, $token);
        $this->answers[] = ['status' => 200, 'body' => self::answer($fill)];
        $started = $this->request($app, 'POST', 'ai/metadata', $ask, $cookies, $background);
        $this->assertSame(202, $started->status, $started->body);
        $id = self::body($started)['background']['id'];
        $stored = Database::open($app->config()->databasePath())->query('SELECT request || answer FROM background_job')->fetchColumn();
        $this->assertFalse(str_contains((string) $stored, 'Bentinho') || str_contains((string) $stored, 'Machado'), 'what was asked and answered is encrypted');
        $done = $call('POST', 'jobs/result', ['id' => $id]);
        $this->assertSame(200, $done->status, $done->body);
        $this->assertSame('Machado de Assis', self::body($done)['preview']['authors'][0]);
        $this->assertSame('process', Database::open($app->config()->databasePath())->query('SELECT runner FROM background_job')->fetchColumn());
        // Only the browser that asked can read it.
        [, $otherCookies, $otherCsrf] = $this->signIn($app);
        $this->assertSame('job_not_found', self::errorCode($this->request($app, 'POST', 'jobs/result', ['id' => $id], $otherCookies, $otherCsrf)));
        // Without the header, the same request answers as before.
        $this->answers[] = ['status' => 200, 'body' => self::answer($fill)];
        $this->assertSame('Machado de Assis', self::body($call('POST', 'ai/metadata', $ask))['preview']['authors'][0]);

        // No separate process and no way to answer first (as here): the work runs while the request waits, and its
        // answer, an error too, waits for the page in the job.
        $app->jobProcess = static fn (string $id, string $token): bool => false;
        $this->answers[] = ['status' => 429, 'body' => '{"error":{"code":"insufficient_quota","message":"You exceeded your quota."}}'];
        $waited = $this->request($app, 'POST', 'ai/metadata', $ask, $cookies, $background);
        $this->assertSame(200, $waited->status);
        $id = json_decode(trim($waited->output()), true)['background']['id'];
        $failed = $call('POST', 'jobs/result', ['id' => $id]);
        $this->assertSame(['ai_quota', 402], [self::errorCode($failed), $failed->status]);
    }

    public function testABackgroundRequestTheServerStoppedSaysSo(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        // A process that took the job and was stopped: on Linux its end shows at once, elsewhere after five minutes of silence.
        $pid = 0;
        $app->jobProcess = function (string $id) use ($app, &$pid): bool {
            Database::open($app->config()->databasePath())->prepare("UPDATE background_job SET state = 'running', runner = 'process', pid = ?, beat_at = ? WHERE id = ?")
                ->execute([$pid ?: null, $this->now, $id]);
            return true;
        };
        foreach ([4_194_000, 0] as $pid) {
            $started = $this->request($app, 'POST', 'ai/metadata', ['id' => 'x', 'prompt' => 'Fill.'], $cookies, $csrf + [Jobs::HEADER => '1']);
            $id = self::body($started)['background']['id'];
            $this->assertSame(['running', 202], [self::body($call('POST', 'jobs/result', ['id' => $id]))['background']['state'], 202]);
            $this->now += $pid > 0 && is_dir('/proc/self') ? 30 : 301;
            $stopped = $call('POST', 'jobs/result', ['id' => $id]);
            $this->assertSame(['request_interrupted', 500], [self::errorCode($stopped), $stopped->status]);
        }
        $this->assertSame('job_not_found', self::errorCode($call('POST', 'jobs/result', ['id' => str_repeat('0', 32)])));
    }

    public function testABackgroundRequestThePageStopsEndsOnTheServer(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $database = Database::open($app->config()->databasePath());
        $ask = ['id' => $bookId, 'metadata' => ['title' => 'A Test Book', 'authors' => ['Ada Lovelace']]];

        // Only the session that asked stops a job, and only one that has not ended.
        $app->jobProcess = function (string $id) use ($database): bool {
            $database->prepare("UPDATE background_job SET state = 'running', runner = 'process', pid = ?, beat_at = ? WHERE id = ?")->execute([getmypid(), $this->now, $id]);
            return true;
        };
        $id = self::body($this->request($app, 'POST', 'ai/find-covers', $ask, $cookies, $csrf + [Jobs::HEADER => '1']))['background']['id'];
        [, $otherCookies, $otherCsrf] = $this->signIn($app);
        $this->assertSame(['stopped' => false], self::body($this->request($app, 'POST', 'jobs/cancel', ['id' => $id], $otherCookies, $otherCsrf)));
        $this->assertSame(['stopped' => true], self::body($call('POST', 'jobs/cancel', ['id' => $id])));
        $this->assertSame(['stopped' => false], self::body($call('POST', 'jobs/cancel', ['id' => $id])));
        $this->assertSame(['stopped' => false], self::body($call('POST', 'jobs/cancel', ['id' => 'not a job'])));

        // Stopped while the AI searches: at its next beat the job keeps no answer and asks the AI nothing more.
        $worker = new App($this->root, fn (): int => $this->now);
        $worker->openAiPost = $app->openAiPost;
        $app->jobProcess = fn (string $id, string $token): bool => (new Jobs($worker))->work($id, $token);
        $this->sent = [];
        $this->answers[] = function () use ($database): array {
            $database->exec("UPDATE background_job SET state = 'cancelled' WHERE state = 'running'");
            return ['status' => 200, 'body' => self::answer(['covers' => [['imageUrl' => 'https://images.example.org/cover.jpg', 'pageUrl' => null, 'source' => null, 'edition' => null]]])];
        };
        Heartbeat::$interval = 0.0;
        try {
            $started = $this->request($app, 'POST', 'ai/find-covers', $ask, $cookies, $csrf + [Jobs::HEADER => '1']);
        } finally {
            Heartbeat::$interval = 10.0;
        }
        $result = $call('POST', 'jobs/result', ['id' => self::body($started)['background']['id']]);
        $this->assertSame(['request_stopped', 409], [self::errorCode($result), $result->status]);
        $this->assertSame(1, count($this->sent), 'only the search was asked');
        $this->assertFalse(Heartbeat::stopped(), 'the next job starts afresh');
        $this->assertTrue(Heartbeat::tick());
    }

    public function testABackgroundRequestRunsInARealSeparateProcess(): void
    {
        if (Spawn::unavailable() !== null || Spawn::missing() !== []) {
            return;
        }
        // The process keeps the real time, so the site does too.
        $this->now = time();
        [$app, $cookies, $csrf] = $this->installed();
        $call = fn (string $route, array $body) => $this->request($app, 'POST', $route, $body, $cookies, $csrf);
        $direct = $call('ai/metadata', ['id' => 'missing', 'prompt' => 'Fill.']);
        $started = $this->request($app, 'POST', 'ai/metadata', ['id' => 'missing', 'prompt' => 'Fill.'], $cookies, $csrf + [Jobs::HEADER => '1']);
        $this->assertSame(202, $started->status, $started->body);
        $id = self::body($started)['background']['id'];
        $this->assertSame('process', Database::open($app->config()->databasePath())->query('SELECT runner FROM background_job')->fetchColumn(),
            'the command line PHP took the job: ' . (Spawn::lastFailure($app->config()->dataDir()) ?? ''));
        for ($tries = 0; $tries < 100; $tries++) {
            $this->now = time();
            $result = $call('jobs/result', ['id' => $id]);
            if ($result->status !== 202) {
                break;
            }
            usleep(100_000);
        }
        $this->assertSame([$direct->status, $direct->body], [$result->status, $result->body]);
    }

    public function testCoversDrawnInAConversationGoOnOnTheServer(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $image = static fn (array $color): array => ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(1024, 1536, $color))]]])];
        $ok = ['status' => 200, 'body' => self::answer(['verdict' => 'ok', 'problems' => [], 'fix' => '', 'note' => 'Tudo certo.'])];
        $metadata = ['title' => 'O Mapa Secreto', 'authors' => ['Ada Lovelace']];
        // The work runs in a process of its own, which here runs at once; it starts no other.
        $worker = new App($this->root, fn (): int => $this->now);
        $worker->openAiPost = $app->openAiPost;
        $worker->jobProcess = static fn (string $id, string $token): bool => false;
        $app->jobProcess = fn (string $id, string $token): bool => (new Jobs($worker))->work($id, $token);
        array_push($this->answers,
            ['status' => 200, 'body' => self::answer(['brief' => 'Sea fantasy.', 'summary' => 'Fantasia marítima.'])],
            ['status' => 200, 'body' => self::answer(['themes' => [['name' => 'A bússola', 'idea' => 'A compass rose.'], ['name' => 'O fim do mar', 'idea' => 'The edge of the sea.']]])],
            $image([10, 60, 40]), $ok, $image([10, 40, 60]), $ok);
        $started = self::body($call('POST', 'ai/conversations/act', ['kind' => 'covers', 'bookIds' => [$bookId], 'action' => 'generate', 'metadata' => $metadata,
            'uiLanguage' => 'pt-BR', 'versions' => 2, 'tags' => ['retro', 'nothing'], 'notes' => ' Azul. ']));
        $conversation = $started['conversation'];
        $this->assertSame(['covers', [$bookId], 'idle'], [$conversation['kind'], $conversation['bookIds'], $conversation['status']]);
        $view = $conversation['view'];
        $this->assertSame([[1, 'done', 'A bússola'], [2, 'done', 'O fim do mar']], array_map(static fn (array $option): array => [$option['number'], $option['state'], $option['theme']['name']], $view['options']));
        $this->assertSame(['tags' => ['retro'], 'notes' => 'Azul.', 'images' => null, 'ratio' => '2:3', 'scale' => '1'], $view['options'][0]['style']);
        $this->assertSame('ok', $view['options'][0]['candidate']['review']['verdict']);
        $this->assertSame(['brief' => 'Sea fantasy.', 'summary' => 'Fantasia marítima.'], $view['chat']['research']);
        $this->assertSame([['kind' => 'covers', 'key' => 'r1', 'keys' => ['r1-0', 'r1-1'], 'first' => true]], $view['chat']['log']);
        $this->assertSame([null, null, null], [$view['busy'], $view['error'], $view['chatError']]);
        $this->assertSame([], $this->answers, 'research, themes, and two covers each looked at');
        $this->assertTrue(str_contains($this->sent[1]['body']['input'][0]['content'][0]['text'], 'Research brief: Sea fantasy.'), 'the themes start from the research');
        $this->assertTrue(str_contains($this->sent[2]['body']['prompt'], 'A compass rose.'), 'each version is drawn with its theme');
        // Sealed: the server holds no title, no theme and no answer in the clear.
        $stored = (string) $app->pdo()->query('SELECT state || summary FROM ai_conversation')->fetchColumn();
        $this->assertFalse(str_contains($stored, 'Mapa') || str_contains($stored, 'bússola'));

        // The list says what was last said, and the page that opens the book's covers goes on with the conversation.
        $listed = self::body($call('GET', 'ai/conversations'))['conversations'];
        $this->assertSame([$conversation['id'], 'idle', 2, 2], [$listed[0]['id'], $listed[0]['status'], $listed[0]['summary']['drawn'], count($listed[0]['summary']['covers'])]);
        $found = self::body($call('POST', 'ai/conversations/find', ['kind' => 'covers', 'bookIds' => [$bookId]]))['conversation'];
        $this->assertSame($conversation['id'], $found['id']);
        $this->assertSame(null, self::body($call('POST', 'ai/conversations/find', ['kind' => 'metadata', 'bookIds' => [$bookId]]))['conversation']);

        // The version used is kept as applied, without dating the conversation; only a version of it can be.
        $this->assertSame(null, $view['applied']);
        $used = $view['options'][1]['candidate']['id'];
        $this->assertSame(200, $call('POST', 'ai/use-cover', ['id' => $bookId, 'candidate' => $used])->status);
        $this->now += 5;
        $applied = self::body($call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'applied', 'candidate' => $used]))['conversation'];
        $this->assertSame([$used, $conversation['updatedAt']], [$applied['view']['applied'], $applied['updatedAt']]);
        $this->assertSame($used, self::body($call('POST', 'ai/conversations/get', ['id' => $conversation['id']]))['conversation']['view']['applied']);
        $this->assertSame(400, $call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'applied', 'candidate' => 'nothing'])->status);
        $this->assertSame(404, $call('POST', 'ai/conversations/act', ['kind' => 'covers', 'bookIds' => [$bookId], 'action' => 'applied', 'candidate' => $used])->status);

        // A message: the answer, and what it asks to draw again, drawn from the version it names.
        array_push($this->answers, ['status' => 200, 'body' => self::answer(['reply' => 'Redesenho a versão 1.', 'redraw' => [
            ['from' => 1, 'keep' => 'The compass.', 'change' => 'Bigger title.', 'label' => 'título maior'],
        ]])], $image([10, 60, 90]), $ok);
        $this->sent = [];
        $view = self::body($call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'ask', 'text' => 'Título maior na 1.']))['conversation']['view'];
        $this->assertSame(['covers', 'user', 'assistant', 'covers'], array_column($view['chat']['log'], 'kind'));
        $this->assertSame(['Título maior na 1.', 'Redesenho a versão 1.'], [$view['chat']['log'][1]['text'], $view['chat']['log'][2]['text']]);
        $this->assertSame([3, 1, 'título maior', 'done', ['tags' => ['retro'], 'notes' => 'Azul.', 'images' => null, 'ratio' => '2:3', 'scale' => '1']],
            [$view['options'][0]['number'], $view['options'][0]['from'], $view['options'][0]['label'], $view['options'][0]['state'], $view['options'][0]['style']]);
        $chat = $this->sent[0]['body']['input'];
        $this->assertTrue(str_contains($chat[1]['content'][0]['text'], 'Version 1'), 'the covers drawn go with the message');
        $this->assertSame([['type' => 'input_text', 'text' => 'Título maior na 1.']], end($chat)['content']);
        $this->assertTrue(str_contains($this->sent[1]['body']['prompt'], 'Change, which comes first: Bigger title.'));

        // A failure the message meets puts it back for the page's box; one every request would meet stops the rest.
        $this->answers[] = ['status' => 401, 'body' => '{"error":{"code":"invalid_api_key","message":"Incorrect API key provided."}}'];
        $view = self::body($call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'ask', 'text' => 'Outra?']))['conversation']['view'];
        $this->assertSame(['ai_key_rejected', 'Outra?'], [$view['chatError']['code'], $view['returned']['text']]);
        $this->assertSame(4, count($view['chat']['log']));

        // Without a process of its own, the page starts the work, which then runs as any background request.
        $app->jobProcess = static fn (string $id, string $token): bool => false;
        array_push($this->answers, ['status' => 200, 'body' => self::answer(['themes' => [['name' => 'Ilha', 'idea' => 'An island.']]])], $image([90, 60, 10]), $ok);
        $waiting = self::body($call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'generate', 'versions' => 1]));
        $this->assertSame(['working', [$conversation['id'] => 1], 'brief'], [$waiting['conversation']['status'], $waiting['kick'], $waiting['conversation']['view']['busy']]);
        $this->assertSame(['what' => 'brief'], $waiting['conversation']['progress']);
        $run = $this->request($app, 'POST', 'ai/conversation-run', ['id' => $conversation['id']], $cookies, $csrf + [Jobs::HEADER => '1']);
        $this->assertSame([200, ['background' => true]], [$run->status, array_map('is_array', json_decode(trim($run->output()), true))]);
        $done = self::body($call('POST', 'ai/conversations/get', ['id' => $conversation['id'], 'seen' => true]))['conversation'];
        $this->assertSame(['idle', 'Ilha', 'done'], [$done['status'], $done['view']['options'][0]['theme']['name'], $done['view']['options'][0]['state']]);
        $this->assertSame($done['updatedAt'], $done['seenAt']);
        $this->assertSame([], $this->answers, 'the research was kept with the book');

        // A process the server stopped: what it took is given back and taken up again.
        $this->answers[] = ['status' => 200, 'body' => self::answer(['themes' => [['name' => 'Farol', 'idea' => 'A lighthouse.']]])];
        $this->request($app, 'POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'generate', 'versions' => 1], $cookies, $csrf);
        $conversations = new Conversations($app->pdo());
        $key = (new \ReflectionMethod(Guard::class, 'libraryKey'))->invoke(null, $app, Guard::session($app, new Request('GET', [], [], $cookies, '')));
        $conversations->beat('gone', $conversation['id'], $this->now, null);
        $conversations->change($conversation['id'], $key, static function (array $state): array {
            [$state] = Work::for('covers')->claim($state, 'gone');
            return $state;
        }, $this->now);
        $this->assertSame('working', self::body($call('POST', 'ai/conversations/get', ['id' => $conversation['id']]))['conversation']['status']);
        $this->now += Conversations::RUNNER_GONE + 1;
        $app->jobProcess = fn (string $id, string $token): bool => (new Jobs($worker))->work($id, $token);
        array_push($this->answers, $image([20, 20, 20]), $ok);
        $revived = self::body($call('POST', 'ai/conversations/get', ['id' => $conversation['id']]))['conversation'];
        $this->assertSame(['idle', 'Farol', 'done'], [$revived['status'], $revived['view']['options'][0]['theme']['name'], $revived['view']['options'][0]['state']]);

        // Stopping leaves what was not started; deleting ends the conversation.
        $this->assertSame('idle', self::body($call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'stop']))['conversation']['status']);
        $this->assertSame(200, $call('POST', 'ai/conversations/delete', ['id' => $conversation['id']])->status);
        $this->assertSame([], self::body($call('GET', 'ai/conversations'))['conversations']);
        $this->assertSame('conversation_not_found', self::errorCode($call('POST', 'ai/conversations/get', ['id' => $conversation['id']])));
    }

    public function testCoversStartedOverResearchTheBookAgainAndKeepTheConversationBefore(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $image = static fn (array $color): array => ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(1024, 1536, $color))]]])];
        $ok = ['status' => 200, 'body' => self::answer(['verdict' => 'ok', 'problems' => [], 'fix' => '', 'note' => 'Certo.'])];
        $themes = static fn (string $name): array => ['status' => 200, 'body' => self::answer(['themes' => [['name' => $name, 'idea' => 'An idea.']]])];
        $worker = new App($this->root, fn (): int => $this->now);
        $worker->openAiPost = $app->openAiPost;
        $worker->jobProcess = static fn (string $id, string $token): bool => false;
        $app->jobProcess = fn (string $id, string $token): bool => (new Jobs($worker))->work($id, $token);
        $metadata = ['title' => 'O Mapa Secreto', 'authors' => ['Ada Lovelace'], 'seriesName' => 'Mapas', 'seriesIndex' => 1];
        $generate = fn (array $more = []): array => self::body($call('POST', 'ai/conversations/act', ['kind' => 'covers', 'bookIds' => [$bookId],
            'action' => 'generate', 'metadata' => $metadata, 'uiLanguage' => 'pt-BR', 'versions' => 1] + $more))['conversation'];

        array_push($this->answers, ['status' => 200, 'body' => self::answer(['brief' => 'First research.', 'summary' => 'Primeira pesquisa.'])],
            $themes('A bússola'), $image([10, 60, 40]), $ok);
        $first = $generate();
        $this->assertSame('Primeira pesquisa.', $first['view']['chat']['research']['summary']);

        // Started over: the research is asked for again, and the conversation before stays, with its covers.
        $this->now += 10;
        array_push($this->answers, ['status' => 200, 'body' => self::answer(['brief' => 'Second research.', 'summary' => 'Segunda pesquisa.'])],
            $themes('O farol'), $image([10, 40, 60]), $ok);
        $second = $generate(['anew' => true]);
        $this->assertSame([], $this->answers, 'research, themes and a cover looked at');
        $this->assertTrue($first['id'] !== $second['id']);
        $this->assertSame(['Segunda pesquisa.', 'O farol', 1], [$second['view']['chat']['research']['summary'], $second['view']['options'][0]['theme']['name'], count($second['view']['options'])]);
        $listed = self::body($call('GET', 'ai/conversations'))['conversations'];
        $this->assertSame([$second['id'], $first['id']], array_column($listed, 'id'));
        $this->assertSame('A bússola', self::body($call('POST', 'ai/conversations/get', ['id' => $first['id']]))['conversation']['view']['options'][0]['theme']['name']);
        $this->assertSame($second['id'], self::body($call('POST', 'ai/conversations/find', ['kind' => 'covers', 'bookIds' => [$bookId]]))['conversation']['id']);

        // More covers in it start from its own research, which is now the one kept for the book.
        array_push($this->answers, $themes('A ilha'), $image([60, 40, 10]), $ok);
        $more = self::body($call('POST', 'ai/conversations/act', ['id' => $second['id'], 'action' => 'generate', 'metadata' => $metadata, 'versions' => 1]))['conversation'];
        $this->assertSame([[], 2], [$this->answers, count($more['view']['options'])]);
        $this->assertTrue(str_contains($this->sent[array_key_last($this->sent) - 2]['body']['input'][0]['content'][0]['text'], 'Research brief: Second research.'));

        // A series started over researches every book again; one that is not takes what was kept.
        $plan = ['concept' => 'Maps.', 'typography' => 'Serif.', 'layout' => 'Top.', 'palette' => 'Blue.', 'technique' => 'Ink.', 'recurringElement' => 'A compass.', 'volumeMark' => 'Roman numerals.',
            'covers' => [['bookId' => $bookId, 'titleText' => 'O Mapa Secreto', 'subtitleText' => '', 'authorText' => 'Ada', 'volumeText' => 'I', 'motif' => 'A map.']]];
        $series = fn (array $more = []): array => self::body($call('POST', 'ai/conversations/act', ['kind' => 'series-covers', 'bookIds' => [$bookId], 'action' => 'generate',
            'books' => [['id' => $bookId, 'metadata' => $metadata]], 'titles' => ['O Mapa Secreto'], 'sets' => 1, 'uiLanguage' => 'pt-BR'] + $more))['conversation'];
        array_push($this->answers, $themes('Ilhas'), ['status' => 200, 'body' => self::answer($plan)], $image([10, 60, 40]), $ok);
        $this->sent = [];
        $kept = $series();
        $this->assertSame([[], 'done'], [$this->answers, $kept['view']['sets'][0]['tiles'][$bookId]['state']]);
        $this->assertTrue(str_contains($this->sent[0]['body']['input'][0]['content'][0]['text'], 'Second research.'), 'the research kept for the book');
        array_push($this->answers, ['status' => 200, 'body' => self::answer(['brief' => 'Third research.', 'summary' => 'Terceira.'])],
            $themes('Faróis'), ['status' => 200, 'body' => self::answer($plan)], $image([10, 40, 60]), $ok);
        $this->sent = [];
        $again = $series(['anew' => true]);
        $this->assertSame([[], 'done'], [$this->answers, $again['view']['sets'][0]['tiles'][$bookId]['state']]);
        $this->assertTrue(str_contains($this->sent[1]['body']['input'][0]['content'][0]['text'], 'Third research.'), 'the series starts from the new research');
        $this->assertSame(4, count(self::body($call('GET', 'ai/conversations'))['conversations']));
    }

    public function testCoversAskedForWhileTheAiWorksWaitInLineFromTheSameResearch(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub());
        $image = static fn (array $color): array => ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(1024, 1536, $color))]]])];
        $ok = ['status' => 200, 'body' => self::answer(['verdict' => 'ok', 'problems' => [], 'fix' => '', 'note' => 'Certo.'])];
        $themes = static fn (string $name): array => ['status' => 200, 'body' => self::answer(['themes' => [['name' => $name, 'idea' => 'An idea.']]])];
        $metadata = ['title' => 'O Mapa Secreto', 'authors' => ['Ada Lovelace'], 'seriesName' => 'Mapas', 'seriesIndex' => 1];
        // The work waits for the page to start it: covers are asked for, then more in another style while the book is researched.
        $app->jobProcess = static fn (string $id, string $token): bool => false;
        $act = fn (array $body): array => self::body($call('POST', 'ai/conversations/act', $body + ['metadata' => $metadata, 'uiLanguage' => 'pt-BR', 'versions' => 1]))['conversation'];
        $first = $act(['kind' => 'covers', 'bookIds' => [$bookId], 'action' => 'generate', 'tags' => ['retro']]);
        $this->assertSame(['working', 'brief'], [$first['status'], $first['view']['busy']]);
        $queued = $act(['id' => $first['id'], 'action' => 'generate', 'tags' => ['watercolour'], 'notes' => 'Azul.']);
        $this->assertSame(['working', 'brief', ['r1-0', 'r2-0']], [$queued['status'], $queued['view']['busy'], $queued['view']['drawing']]);
        $this->assertSame([[2, 'pending', ['watercolour']], [1, 'pending', ['retro']]],
            array_map(static fn (array $option): array => [$option['number'], $option['state'], $option['style']['tags']], $queued['view']['options']));

        // One research for both; the second round's themes are chosen before the first cover is drawn, unlike the first round's.
        array_push($this->answers, ['status' => 200, 'body' => self::answer(['brief' => 'Sea fantasy.', 'summary' => 'Fantasia marítima.'])],
            $themes('A bússola'), $themes('O farol'), $image([10, 60, 40]), $ok, $image([10, 40, 60]), $ok);
        $this->request($app, 'POST', 'ai/conversation-run', ['id' => $first['id']], $cookies, $csrf + [Jobs::HEADER => '1'])->output();
        $done = self::body($call('POST', 'ai/conversations/get', ['id' => $first['id']]))['conversation'];
        $this->assertSame([], $this->answers, 'one research, two themes, two covers each looked at');
        $this->assertSame([[2, 'done', 'O farol'], [1, 'done', 'A bússola']],
            array_map(static fn (array $option): array => [$option['number'], $option['state'], $option['theme']['name']], $done['view']['options']));
        $this->assertSame(['idle', null, null], [$done['status'], $done['view']['busy'], $done['view']['error']]);
        $this->assertTrue(str_contains($this->sent[2]['body']['input'][0]['content'][0]['text'], "unlike all of these:\n- A bússola: "));
        $this->assertTrue(str_contains($this->sent[5]['body']['prompt'], 'Azul.'), 'each round is drawn with its own choices');
        $this->assertFalse(str_contains($this->sent[3]['body']['prompt'], 'Azul.'));
        $this->assertSame([['kind' => 'covers', 'key' => 'r1', 'keys' => ['r1-0'], 'first' => true],
            ['kind' => 'covers', 'key' => 'r2', 'keys' => ['r2-0'], 'fresh' => true, 'style' => ['tags' => ['watercolour'], 'notes' => 'Azul.', 'images' => null, 'ratio' => '2:3', 'scale' => '1']]],
            $done['view']['chat']['log']);

        // The busy line shows the covers being drawn while the next ones wait for their themes.
        $state = static function (array $work): array {
            return ['run' => 0, 'items' => count($work), 'work' => array_map(static fn (array $item, int $index): array => $item + ['id' => 'w' . ($index + 1), 'run' => 0, 'after' => [], 'runner' => null],
                $work, array_keys($work)), 'options' => [], 'drawing' => [], 'chat' => null, 'bookId' => 'b', 'error' => null, 'chatError' => null, 'returned' => null];
        };
        $view = Work::for('covers')->view(Work::for('covers')->settle($state([['type' => 'draw', 'key' => 'r1-0', 'state' => 'running'], ['type' => 'themes', 'round' => 'r2', 'state' => 'pending']])));
        $this->assertSame('generate', $view['busy']);

        // A series: the sets asked for while the books are researched wait for that research, and plan and draw after the first.
        $plan = ['concept' => 'Maps.', 'typography' => 'Serif.', 'layout' => 'Top.', 'palette' => 'Blue.', 'technique' => 'Ink.', 'recurringElement' => 'A compass.', 'volumeMark' => 'Roman numerals.',
            'covers' => [['bookId' => $bookId, 'titleText' => 'O Mapa Secreto', 'subtitleText' => '', 'authorText' => 'Ada', 'volumeText' => 'I', 'motif' => 'A map.']]];
        $series = fn (array $body): array => self::body($call('POST', 'ai/conversations/act', $body + ['books' => [['id' => $bookId, 'metadata' => $metadata]],
            'titles' => ['O Mapa Secreto'], 'sets' => 1, 'uiLanguage' => 'pt-BR']))['conversation'];
        $one = $series(['kind' => 'series-covers', 'bookIds' => [$bookId], 'action' => 'generate', 'anew' => true, 'tags' => ['retro']]);
        $two = $series(['id' => $one['id'], 'action' => 'generate', 'tags' => ['watercolour']]);
        $this->assertSame(['working', ['s2', 's1']], [$two['status'], array_column($two['view']['sets'], 'key')]);
        $this->assertSame('ai_busy', self::errorCode($call('POST', 'ai/conversations/act', ['id' => $one['id'], 'action' => 'retry'])), 'only new sets wait in line');
        $this->sent = [];
        array_push($this->answers, ['status' => 200, 'body' => self::answer(['brief' => 'Researched again.', 'summary' => 'De novo.'])],
            $themes('Ilhas'), ['status' => 200, 'body' => self::answer($plan)], $themes('Faróis'), ['status' => 200, 'body' => self::answer($plan)],
            $image([10, 60, 40]), $ok, $image([10, 40, 60]), $ok);
        $this->request($app, 'POST', 'ai/conversation-run', ['id' => $one['id']], $cookies, $csrf + [Jobs::HEADER => '1'])->output();
        $sets = self::body($call('POST', 'ai/conversations/get', ['id' => $one['id']]))['conversation']['view']['sets'];
        $this->assertSame([], $this->answers, 'the books researched once for both sets');
        $this->assertSame([['s2', 'Faróis', 'done', ['watercolour']], ['s1', 'Ilhas', 'done', ['retro']]],
            array_map(static fn (array $set): array => [$set['key'], $set['theme']['name'], $set['tiles'][$bookId]['state'], $set['style']['tags']], $sets));
        $this->assertTrue(str_contains($this->sent[3]['body']['input'][0]['content'][0]['text'], "unlike all of these:\n- Ilhas: "));
    }

    public function testASeriesSetKeepsItsUnityAndVolumeStyleOnTheServer(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $first = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'One', 'identifier' => 'urn:uuid:one']));
        $second = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Two', 'identifier' => 'urn:uuid:two', 'text' => 'Another text.']));
        $image = static fn (array $color): array => ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(1024, 1536, $color))]]])];
        $ok = ['status' => 200, 'body' => self::answer(['verdict' => 'ok', 'problems' => [], 'fix' => '', 'note' => 'Certo.'])];
        $worker = new App($this->root, fn (): int => $this->now);
        $worker->openAiPost = $app->openAiPost;
        $worker->jobProcess = static fn (string $id, string $token): bool => false;
        $app->jobProcess = fn (string $id, string $token): bool => (new Jobs($worker))->work($id, $token);
        $books = [['id' => $first, 'metadata' => ['title' => 'O Mapa', 'authors' => ['Ada Lovelace'], 'seriesName' => 'Mapas', 'seriesIndex' => 1]],
            ['id' => $second, 'metadata' => ['title' => 'O Mar', 'authors' => ['Ada Lovelace'], 'seriesName' => 'Mapas', 'seriesIndex' => 2]]];
        $plan = ['concept' => 'Maps.', 'typography' => 'Author in Gill Sans, bottom left.', 'layout' => 'varies per cover', 'palette' => 'Each its own.', 'technique' => 'varies per cover',
            'recurringElement' => 'The author line.', 'volumeMark' => 'Livro 1, Livro 2.',
            'covers' => [['bookId' => $first, 'titleText' => 'O Mapa', 'subtitleText' => '', 'authorText' => 'Ada', 'volumeText' => 'Livro 1', 'motif' => 'A map.'],
                ['bookId' => $second, 'titleText' => 'O Mar', 'subtitleText' => '', 'authorText' => 'Ada', 'volumeText' => 'Livro 2', 'motif' => 'The sea.']]];
        array_push($this->answers,
            ['status' => 200, 'body' => self::answer(['brief' => 'Book one.'])], ['status' => 200, 'body' => self::answer(['brief' => 'Book two.'])],
            ['status' => 200, 'body' => self::answer(['themes' => [['name' => 'Ilhas', 'idea' => 'One island per book.']]])],
            ['status' => 200, 'body' => self::answer($plan)],
            $image([10, 60, 40]), $ok, $image([10, 40, 60]), $ok);
        $conversation = self::body($call('POST', 'ai/conversations/act', ['kind' => 'series-covers', 'bookIds' => [$first, $second], 'action' => 'generate',
            'books' => $books, 'titles' => ['O Mapa (Mapas #1)', 'O Mar (Mapas #2)'], 'sets' => 1, 'uiLanguage' => 'pt-BR',
            'cohesion' => 'author', 'volumeNumbers' => true, 'volumeStyle' => 'label']))['conversation'];
        $set = $conversation['view']['sets'][0];
        $this->assertSame(['idle', 'author', true, 'label'], [$conversation['status'], $set['cohesion'], $set['volumeNumbers'], $set['volumeStyle']]);
        $this->assertSame([], $this->answers);
        $this->assertTrue(str_contains($this->sent[2]['body']['input'][0]['content'][0]['text'], "Cohesion mode: one shared element (the covers share only the author's name"));
        $this->assertTrue(str_contains($this->sent[3]['body']['input'][0]['content'][0]['text'], 'as a short label with its numeral in the book\'s own language'));
        $this->assertTrue(str_contains($this->sent[4]['body']['prompt'], CoverDesign::volumeOn('label')));
        $this->assertSame('https://api.openai.com/v1/images/edits', $this->sent[6]['url']);
        $this->assertSame('low', $this->sent[6]['body']['input_fidelity']);
        $this->assertTrue(str_contains($this->sent[6]['body']['prompt'], "shown ONLY for what the covers share: only the author's name"));
        $this->assertTrue(str_contains($this->sent[6]['body']['prompt'], "Volume mark: Livro 2\n"));
        $review = $this->sent[7]['body']['input'][0]['content'][0]['text'];
        $this->assertTrue(str_contains($review, "Cohesion mode: one shared element (the covers share only the author's name"));
        $this->assertTrue(str_contains($review, "the first cover of this set, for what the covers share only: only the author's name"));
    }

    public function testASeriesCoversAreDrawnOnTheServerSetBySet(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $first = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'One', 'identifier' => 'urn:uuid:one']));
        $second = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Two', 'identifier' => 'urn:uuid:two', 'text' => 'Another text.']));
        $image = static fn (array $color): array => ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(1024, 1536, $color))]]])];
        $ok = ['status' => 200, 'body' => self::answer(['verdict' => 'ok', 'problems' => [], 'fix' => '', 'note' => 'Certo.'])];
        $worker = new App($this->root, fn (): int => $this->now);
        $worker->openAiPost = $app->openAiPost;
        $worker->jobProcess = static fn (string $id, string $token): bool => false;
        $app->jobProcess = fn (string $id, string $token): bool => (new Jobs($worker))->work($id, $token);
        $books = [['id' => $first, 'metadata' => ['title' => 'O Mapa', 'authors' => ['Ada Lovelace'], 'seriesName' => 'Mapas', 'seriesIndex' => 1]],
            ['id' => $second, 'metadata' => ['title' => 'O Mar', 'authors' => ['Ada Lovelace'], 'seriesName' => 'Mapas', 'seriesIndex' => 2]]];
        $plan = ['concept' => 'Maps.', 'typography' => 'Serif.', 'layout' => 'Top.', 'palette' => 'Blue.', 'technique' => 'Ink.', 'recurringElement' => 'A compass.', 'volumeMark' => 'Roman numerals.',
            'covers' => [['bookId' => $first, 'titleText' => 'O Mapa', 'subtitleText' => '', 'authorText' => 'Ada', 'volumeText' => 'I', 'motif' => 'A map.'],
                ['bookId' => $second, 'titleText' => 'O Mar', 'subtitleText' => '', 'authorText' => 'Ada', 'volumeText' => 'II', 'motif' => 'The sea.']]];
        array_push($this->answers,
            ['status' => 200, 'body' => self::answer(['brief' => 'Book one.'])], ['status' => 200, 'body' => self::answer(['brief' => 'Book two.'])],
            ['status' => 200, 'body' => self::answer(['themes' => [['name' => 'Ilhas', 'idea' => 'One island per book.']]])],
            ['status' => 200, 'body' => self::answer($plan)],
            $image([10, 60, 40]), $ok, $image([10, 40, 60]), $ok);
        $conversation = self::body($call('POST', 'ai/conversations/act', ['kind' => 'series-covers', 'bookIds' => [$first, $second], 'action' => 'generate',
            'books' => $books, 'titles' => ['O Mapa (Mapas #1)', 'O Mar (Mapas #2)'], 'sets' => 1, 'uiLanguage' => 'pt-BR']))['conversation'];
        $set = $conversation['view']['sets'][0];
        $this->assertSame(['idle', 1, 'collection', false, 'Ilhas', 'done', 'done'], [$conversation['status'], $set['number'], $set['cohesion'], $set['volumeNumbers'], $set['theme']['name'], $set['tiles'][$first]['state'], $set['tiles'][$second]['state']]);
        $this->assertSame([], $this->answers);
        $this->assertSame('https://api.openai.com/v1/images/edits', $this->sent[6]['url'], 'the second cover is drawn from the first');
        $this->assertSame('low', $this->sent[6]['body']['input_fidelity'], 'collection mode keeps typographic voice without cloning layout');
        $this->assertTrue(str_contains($this->sent[6]['body']['prompt'], 'The sea.'), 'with the set\'s plan');
        $this->assertTrue(str_contains($this->sent[6]['body']['prompt'], "Volume mark: (none)\n"), 'volume marks are stripped when volumeNumbers is off');
        $this->assertTrue(str_contains($this->sent[7]['body']['input'][0]['content'][0]['text'], 'Cohesion mode: collection'), 'review respects collection cohesion');
        $this->assertTrue(str_contains($this->sent[7]['body']['input'][0]['content'][2]['text'], 'No volume numbers, Roman numerals'), 'review checks against unrequested volume numbers');
        $this->assertSame([['kind' => 'sets', 'key' => 'r1', 'keys' => ['s1'], 'first' => true]], $conversation['view']['chat']['log']);

        // What drew each cover is kept with it, word for word, and given only when asked for.
        $this->assertSame([true, true], [$set['tiles'][$first]['sent'], $set['tiles'][$second]['sent']], 'the page only learns it is there');
        $prompt = static fn (string $book, string $key = 's1'): array => self::body($call('POST', 'ai/conversations/prompt', ['id' => $conversation['id'], 'set' => $key, 'book' => $book]));
        $this->assertSame(['text' => $this->sent[4]['body']['prompt']], $prompt($first)['sent'], 'the first cover, from words alone');
        $this->assertSame(['text' => $this->sent[6]['body']['prompt'], 'model' => 1], $prompt($second)['sent'], 'the second, with the set\'s first cover');
        $this->assertTrue(str_starts_with($prompt($second)['sent']['text'], CoverDesign::INSTRUCTIONS));
        $this->assertSame('not_found', self::errorCode($call('POST', 'ai/conversations/prompt', ['id' => $conversation['id'], 'set' => 's9', 'book' => $first])));

        // The list shows the series as a pile of the set's books, the first book first.
        $pile = [$set['tiles'][$first]['candidate']['history'], $set['tiles'][$second]['candidate']['history']];
        $listed = self::body($call('GET', 'ai/conversations'))['conversations'][0];
        $this->assertSame([$pile, 2], [$listed['summary']['covers'], $listed['summary']['v']]);

        // A summary made before (the first book of each set) is made again once; the conversation keeps its place and is not new.
        $conversations = new Conversations($app->pdo());
        $key = (new \ReflectionMethod(Guard::class, 'libraryKey'))->invoke(null, $app, Guard::session($app, new Request('GET', [], [], $cookies, '')));
        $conversations->change($conversation['id'], $key, static fn (array $state): array => ['meta' => ['summary' => ['who' => 'ai', 'sets' => 1, 'covers' => [$pile[0]], 'failed' => false]] + $state['meta']] + $state, $this->now);
        $before = $conversations->list($key)[0];
        $this->assertSame([[$pile[0]], false], [$before['summary']['covers'], isset($before['summary']['v'])]);
        $this->now += 60;
        $after = self::body($call('GET', 'ai/conversations'))['conversations'][0];
        $this->assertSame([$pile, 2, 1, $before['updatedAt']], [$after['summary']['covers'], $after['summary']['v'], $after['summary']['sets'], $after['updatedAt']]);
        $this->assertSame([$pile, $before['seenAt']], [$conversations->list($key)[0]['summary']['covers'], $conversations->list($key)[0]['seenAt']], 'written, not dated');
        $this->assertFalse(Work::for('series-covers')->outdated($after['summary']));
        $this->assertFalse(Work::for('covers')->outdated(['covers' => []]), 'a kind whose summary did not change');

        // The covers used are kept as applied, book by book; a cover not of the conversation is not.
        $this->assertSame([], (array) $conversation['view']['applied']);
        $firstCover = $set['tiles'][$first]['candidate']['id'];
        $view = self::body($call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'applied',
            'covers' => [$first => $firstCover, $second => 'nothing']]))['conversation']['view'];
        $this->assertSame([$first => $firstCover], $view['applied']);

        // Some covers again in their set from the conversation; once the first candidate is gone, its history is the model.
        array_map('unlink', glob($app->libraryDir() . '/tmp/ai/*') ?: []);
        array_push($this->answers, ['status' => 200, 'body' => self::answer(['reply' => 'Refaço o livro 2.', 'redraw' => [
            ['set' => 1, 'books' => [2], 'keep' => 'All.', 'change' => 'Bigger numeral.', 'label' => 'numeral maior'],
        ]])], $image([20, 40, 60]), $ok);
        $view = self::body($call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'ask', 'text' => 'Numeral maior no 2.']))['conversation']['view'];
        $this->assertSame(['sets', 'user', 'assistant', 'sets'], array_column($view['chat']['log'], 'kind'));
        $this->assertSame(['done', 'numeral maior'], [$view['sets'][0]['tiles'][$second]['state'], $view['sets'][0]['tiles'][$second]['label']]);
        $this->assertSame('https://api.openai.com/v1/images/edits', $this->sent[9]['url']);
        $this->assertTrue(str_contains($this->sent[9]['body']['prompt'], 'Change, which comes first: Bigger numeral.'));
        $this->assertSame($this->sent[9]['body']['prompt'], $prompt($second)['sent']['text'], 'a cover drawn again keeps what drew it');

        // The first cover drawn again alone: the other covers are marked, and drawn again from it when asked.
        array_push($this->answers, $image([30, 30, 30]), $ok);
        $view = self::body($call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'redo', 'set' => 's1', 'book' => $first]))['conversation']['view'];
        $this->assertSame(true, $view['sets'][0]['tiles'][$second]['stale']);
        $this->assertFalse($view['applied'][$first] === $view['sets'][0]['tiles'][$first]['candidate']['id'], 'a cover drawn again is not the one applied');
        array_push($this->answers, $image([40, 40, 40]), $ok);
        $view = self::body($call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'redo-stale', 'set' => 's1']))['conversation']['view'];
        $this->assertFalse(isset($view['sets'][0]['tiles'][$second]['stale']));
        $this->assertSame([], $this->answers);
        $this->assertSame('series-covers', self::body($call('POST', 'ai/conversations/find', ['kind' => 'series-covers', 'bookIds' => [$second, $first]]))['conversation']['kind']);

        // A cover deleted from the history leaves the pile (the page shows the books' own covers once none is left).
        $pile = self::body($call('GET', 'ai/conversations'))['conversations'][0]['summary']['covers'];
        $this->assertSame(2, count($pile));
        $this->assertSame(['deleted' => 1, 'inUse' => 0], self::body($call('POST', 'covers/delete', ['ids' => [$pile[1]]])));
        $this->assertSame([$pile[0]], self::body($call('GET', 'ai/conversations'))['conversations'][0]['summary']['covers']);
        $this->assertSame(['deleted' => 1, 'inUse' => 0], self::body($call('POST', 'covers/delete', ['ids' => [$pile[0]]])));
        $this->assertSame([], self::body($call('GET', 'ai/conversations'))['conversations'][0]['summary']['covers']);
    }

    public function testCoversAreRedrawnFromTheBooksOwnWithoutResearch(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $first = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'One', 'identifier' => 'urn:uuid:one', 'cover' => self::jpeg(1400, 2100, [200, 40, 40])]));
        $second = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Two', 'identifier' => 'urn:uuid:two', 'text' => 'Another text.', 'cover' => self::jpeg(600, 900, [40, 40, 200])]));
        $bare = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Three', 'identifier' => 'urn:uuid:three', 'text' => 'A third text.', 'cover' => false]));
        $image = static fn (array $color): array => ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(1024, 1536, $color))]]])];
        $ok = ['status' => 200, 'body' => self::answer(['verdict' => 'ok', 'problems' => [], 'fix' => '', 'note' => 'Certo.'])];
        $worker = new App($this->root, fn (): int => $this->now);
        $worker->openAiPost = $app->openAiPost;
        $worker->jobProcess = static fn (string $id, string $token): bool => false;
        $app->jobProcess = fn (string $id, string $token): bool => (new Jobs($worker))->work($id, $token);
        $books = [['id' => $first, 'metadata' => ['title' => 'O Mapa', 'authors' => ['Ada Lovelace'], 'seriesName' => 'Mapas', 'seriesIndex' => 1]],
            ['id' => $second, 'metadata' => ['title' => 'O Mar', 'authors' => ['Ada Lovelace'], 'seriesName' => 'Mapas', 'seriesIndex' => 2]]];
        $notes = 'Same covers, painterly; no blurbs.';

        // A set from the books' current covers: nothing researched, themed or planned; each cover is drawn from its own, the second also from the first one drawn.
        array_push($this->answers, $image([10, 60, 40]), $ok, $image([10, 40, 60]), $ok);
        $conversation = self::body($call('POST', 'ai/conversations/act', ['kind' => 'series-covers', 'bookIds' => [$first, $second], 'action' => 'generate',
            'books' => $books, 'titles' => ['O Mapa (Mapas #1)', 'O Mar (Mapas #2)'], 'sets' => 1, 'current' => true, 'tags' => ['painterly'], 'notes' => $notes,
            'uiLanguage' => 'pt-BR']))['conversation'];
        $set = $conversation['view']['sets'][0];
        $this->assertSame([true, null, 'done', 'done'], [$set['current'], $set['theme'], $set['tiles'][$first]['state'], $set['tiles'][$second]['state']]);
        $this->assertSame([], $this->answers, 'two covers, each looked at: no research, themes or plan');
        $this->assertSame(['https://api.openai.com/v1/images/edits', 'https://api.openai.com/v1/images/edits'], [$this->sent[0]['url'], $this->sent[2]['url']]);
        [$one, $two] = [$this->sent[0]['body'], $this->sent[2]['body']];
        $this->assertSame([1, 2, 'low', 'low'], [count($one['images']), count($two['images']), $one['input_fidelity'], $two['input_fidelity']]);
        // The first cover is larger than the standard size: redrawn at its own, as a JPEG, the compression a number in the JSON.
        $this->assertSame(['jpeg', 95], [$one['output_format'] ?? null, $one['output_compression'] ?? null]);
        $this->assertFalse(isset($two['output_format']), 'the second, smaller cover comes as the model draws it');
        $this->assertTrue(str_starts_with($one['prompt'], CoverDesign::RESTYLE));
        $this->assertTrue(str_contains($one['prompt'], "Notes from the reader, which come first: $notes"));
        $this->assertFalse(str_contains($one['prompt'], 'Research brief'));
        $this->assertTrue(str_contains($two['prompt'], 'The second attached image is the first cover of this set, already redrawn in the new style'));
        $sentCover = base64_decode(substr($one['images'][0]['image_url'], strlen('data:image/jpeg;base64,')));
        $this->assertSame([1024, 1536], array_slice(getimagesizefromstring($sentCover), 0, 2), 'the book\'s own cover, at the size the AI draws');
        $this->assertTrue(self::near([200, 40, 40], self::colorAt($sentCover)), 'the first book\'s cover');
        $this->assertTrue(self::near([40, 40, 200], self::colorAt(base64_decode(substr($two['images'][0]['image_url'], strlen('data:image/jpeg;base64,'))))), 'the second book\'s cover');
        $review = $this->sent[1]['body']['input'][0]['content'];
        $this->assertTrue(str_contains(end($review)['type'] === 'input_image' ? $review[count($review) - 2]['text'] : '', "The reader asked for this change, which comes before the rules above; it is a problem only when the cover clearly does not show it: $notes"),
            'the review checks what was asked of the cover');
        $prompt = static fn (string $book): array => self::body($call('POST', 'ai/conversations/prompt', ['id' => $conversation['id'], 'set' => 's1', 'book' => $book]))['sent'];
        $this->assertSame([1, null, 1], [$prompt($first)['current'], $prompt($first)['model'] ?? null, $prompt($second)['model']]);

        // Asked in the conversation, a new set from the current covers; the AI knows how the first came.
        array_push($this->answers, ['status' => 200, 'body' => self::answer(['reply' => 'Refaço a partir das capas atuais.', 'redraw' => [
            ['set' => 0, 'books' => [], 'keep' => '', 'change' => 'Watercolour instead.', 'label' => 'aquarela', 'current' => true],
        ]])], ['status' => 200, 'body' => self::answer(['keepLook' => false])], $image([1, 2, 3]), $ok, $image([3, 2, 1]), $ok);
        $view = self::body($call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'ask', 'text' => 'Em aquarela, das capas originais.']))['conversation']['view'];
        $this->assertSame([true, 'done', 'done'], [$view['sets'][0]['current'], $view['sets'][0]['tiles'][$first]['state'], $view['sets'][0]['tiles'][$second]['state']]);
        $this->assertTrue(str_contains($this->sent[4]['body']['input'][0]['content'][0]['text'], CoverDesign::FROM_CURRENT));
        $this->assertTrue(str_contains($this->sent[5]['body']['input'][0]['content'][0]['text'], 'Watercolour instead.'), 'the change is read once, for the whole set');
        $this->assertTrue(str_starts_with($this->sent[6]['body']['prompt'], CoverDesign::RESTYLE));
        $this->assertSame([], $this->answers);

        // One book: its versions are drawn from its cover, without research or themes; the conversation starts with them.
        // Asked only in words, the text model reads whether they ask for another look first.
        $sent = count($this->sent) + 1;
        array_push($this->answers, ['status' => 200, 'body' => self::answer(['keepLook' => false])], $image([9, 9, 9]), $ok);
        $view = self::body($call('POST', 'ai/conversations/act', ['kind' => 'covers', 'bookIds' => [$first], 'action' => 'generate', 'metadata' => ['title' => 'O Mapa', 'authors' => ['Ada Lovelace']],
            'versions' => 1, 'current' => true, 'notes' => 'Painterly.', 'uiLanguage' => 'pt-BR']))['conversation']['view'];
        $this->assertSame([true, 'done', null], [$view['options'][0]['current'], $view['options'][0]['state'], $view['options'][0]['theme']]);
        $this->assertSame([['kind' => 'covers', 'key' => 'r1', 'keys' => ['r1-0'], 'first' => true]], $view['chat']['log']);
        $this->assertSame(['https://api.openai.com/v1/images/edits', 1, 'low'], [$this->sent[$sent]['url'], count($this->sent[$sent]['body']['images']),
            $this->sent[$sent]['body']['input_fidelity']]);
        $this->assertTrue(str_contains($this->sent[$sent - 1]['body']['input'][0]['content'][0]['text'], 'Painterly.'));
        $this->assertSame([], $this->answers);

        // A book without a cover gets a new one, from words.
        array_push($this->answers, $image([5, 5, 5]));
        $candidate = self::body($call('POST', 'ai/generate-cover', ['id' => $bare, 'metadata' => ['title' => 'Three'], 'current' => true]))['candidate'];
        $this->assertFalse($candidate['fromModel']);
        $this->assertSame('https://api.openai.com/v1/images/generations', end($this->sent)['url']);
    }

    public function testASetOfCurrentCoversIsMadeBetterEachAsItIs(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $first = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'One', 'identifier' => 'urn:uuid:one', 'cover' => self::jpeg(1400, 2100, [200, 40, 40])]));
        $second = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Two', 'identifier' => 'urn:uuid:two', 'text' => 'Another text.', 'cover' => self::jpeg(600, 900, [40, 40, 200])]));
        $image = static fn (array $color): array => ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(1024, 1536, $color))]]])];
        $worker = new App($this->root, fn (): int => $this->now);
        $worker->openAiPost = $app->openAiPost;
        $worker->jobProcess = static fn (string $id, string $token): bool => false;
        $app->jobProcess = fn (string $id, string $token): bool => (new Jobs($worker))->work($id, $token);
        $books = [['id' => $first, 'metadata' => ['title' => 'O Mapa', 'authors' => ['Ada Lovelace'], 'seriesName' => 'Mapas', 'seriesIndex' => 1]],
            ['id' => $second, 'metadata' => ['title' => 'O Mar', 'authors' => ['Ada Lovelace'], 'seriesName' => 'Mapas', 'seriesIndex' => 2]]];
        $generate = static fn (array $more = []): array => ['kind' => 'series-covers', 'bookIds' => [$first, $second], 'action' => 'generate', 'books' => $books,
            'titles' => ['O Mapa (Mapas #1)', 'O Mar (Mapas #2)'], 'sets' => 1, 'current' => true, 'uiLanguage' => 'pt-BR'] + $more;

        // Asked nothing: each cover only made better from its own, at the resolution chosen; none follows the first, none is read or looked at.
        array_push($this->answers, $image([10, 60, 40]), $image([10, 40, 60]));
        $set = self::body($call('POST', 'ai/conversations/act', $generate(['scale' => '1.5'])))['conversation']['view']['sets'][0];
        $this->assertSame(['done', 'done'], [$set['tiles'][$first]['state'], $set['tiles'][$second]['state']]);
        $this->assertSame([], $this->answers);
        $this->assertSame([2, 'https://api.openai.com/v1/images/edits', 'https://api.openai.com/v1/images/edits'], [count($this->sent), $this->sent[0]['url'], $this->sent[1]['url']]);
        [$one, $two] = [$this->sent[0]['body'], $this->sent[1]['body']];
        $this->assertSame(['high', 'high'], [$one['input_fidelity'], $two['input_fidelity']]);
        $this->assertFalse(isset($one['images']) || isset($two['images']), 'each from its own cover alone');
        $this->assertTrue(str_starts_with($two['prompt'], AiService::ENHANCE_INSTRUCTIONS));
        // Half as large again: 1400 × 2100 from its own size, 600 × 900 from the standard one.
        $this->assertSame(['2096x3152', '1536x2304'], [$one['size'], $two['size']]);

        // A small change in words: read once for the whole set.
        array_push($this->answers, ['status' => 200, 'body' => self::answer(['keepLook' => true])], $image([1, 2, 3]), $image([3, 2, 1]));
        self::body($call('POST', 'ai/conversations/act', $generate(['notes' => 'Sem os selos de prêmio.'])));
        $this->assertSame([], $this->answers);
        $this->assertSame(['https://api.openai.com/v1/responses', 'https://api.openai.com/v1/images/edits', 'https://api.openai.com/v1/images/edits'],
            array_column(array_slice($this->sent, 2), 'url'));
        $this->assertTrue(str_starts_with($this->sent[4]['body']['prompt'], AiService::EDIT_INSTRUCTIONS));
        $this->assertTrue(str_contains($this->sent[4]['body']['prompt'], 'The change the reader asks for: Sem os selos de prêmio.'));
    }

    /** The colour near the lower right corner of an image, away from the light square of the test covers. */
    private static function colorAt(string $bytes): array
    {
        $image = imagecreatefromstring($bytes);
        $rgb = imagecolorat($image, intdiv(imagesx($image) * 3, 4), intdiv(imagesy($image) * 3, 4));
        return [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
    }

    /** Whether two colours are the same but for what JPEG changes. */
    private static function near(array $expected, array $actual): bool
    {
        return max(array_map(static fn (int $a, int $b): int => abs($a - $b), $expected, $actual)) <= 12;
    }

    public function testDetailsFilledInAConversationGoOnOnTheServer(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $first = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'One', 'identifier' => 'urn:uuid:one']));
        $second = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Two', 'identifier' => 'urn:uuid:two', 'text' => 'Another text.']));
        $worker = new App($this->root, fn (): int => $this->now);
        $worker->openAiPost = $app->openAiPost;
        $worker->jobProcess = static fn (string $id, string $token): bool => false;
        $app->jobProcess = fn (string $id, string $token): bool => (new Jobs($worker))->work($id, $token);
        $book = static fn (string $id, string $title, int $index): array => ['id' => $id, 'title' => $title, 'subtitle' => null, 'authors' => ['Ada Lovelace'],
            'sortAuthor' => 'Lovelace, Ada', 'language' => 'pt-BR', 'publisher' => null, 'publishedDate' => null, 'description' => null, 'tags' => ['Fantasia'],
            'isbn' => null, 'seriesName' => 'Mapas', 'seriesIndex' => $index];

        // One book: a preview, then a message that changes it.
        $this->answers[] = ['status' => 200, 'body' => self::answer(['note' => 'Achei na editora.'] + array_diff_key($book($first, 'O Mapa', 1), ['id' => 1]))];
        $view = self::body($call('POST', 'ai/conversations/act', ['kind' => 'metadata', 'bookIds' => [$first], 'action' => 'generate', 'metadata' => ['title' => 'One'],
            'prompt' => 'Fill in the details.', 'notes' => 'Série Mapas.', 'uiLanguage' => 'pt-BR']))['conversation']['view'];
        $this->assertSame(['O Mapa', 'preview', 'Achei na editora.'], [$view['preview']['title'], $view['chat']['log'][0]['kind'], $view['chat']['log'][0]['note']]);
        $this->assertTrue(str_starts_with($this->sent[0]['body']['input'][0]['content'][0]['text'], "Fill in the details.\n\nNotes from the reader, which come first: Série Mapas.\n"));
        $this->answers[] = ['status' => 200, 'body' => self::answer(['reply' => 'Mudei o título.', 'preview' => array_diff_key($book($first, 'O Mapa Antigo', 1), ['id' => 1])])];
        $conversation = self::body($call('POST', 'ai/conversations/find', ['kind' => 'metadata', 'bookIds' => [$first]]))['conversation'];
        $view = self::body($call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'ask', 'text' => 'Título antigo.']))['conversation']['view'];
        $last = end($view['chat']['log']);
        $this->assertSame(['O Mapa Antigo', 'O Mapa', 'Mudei o título.'], [$view['preview']['title'], $last['before']['title'], $last['text']]);

        // The preview saved is kept as applied until the AI brings another; the one before it was not.
        $this->assertFalse($view['applied']);
        $this->assertFalse(self::body($call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'applied', 'key' => $view['chat']['log'][0]['key']]))['conversation']['view']['applied']);
        $this->assertTrue(self::body($call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'applied', 'key' => $last['key']]))['conversation']['view']['applied']);
        $this->assertSame(400, $call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'applied', 'key' => 'm99'])->status);
        $this->answers[] = ['status' => 200, 'body' => self::answer(['reply' => 'Mudei de novo.', 'preview' => array_diff_key($book($first, 'O Mapa Novo', 1), ['id' => 1])])];
        $this->assertFalse(self::body($call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'ask', 'text' => 'Outro título.']))['conversation']['view']['applied']);
        $this->sent = [];

        // Several books: the first alone, then the others with it as an example; the round goes into the conversation.
        array_push($this->answers, ['status' => 200, 'body' => self::answer(['books' => [$book($second, 'O Mar', 2)]])],
            ['status' => 200, 'body' => self::answer(['books' => [$book($first, 'O Mapa', 1)]])]);
        $view = self::body($call('POST', 'ai/conversations/act', ['kind' => 'batch', 'bookIds' => [$first, $second], 'action' => 'generate', 'prompt' => 'Fill these in.',
            'order' => [$second, $first], 'sets' => [$first => 'series:mapas', $second => 'series:mapas'], 'uiLanguage' => 'pt-BR']))['conversation']['view'];
        $this->assertSame(['O Mapa', 'O Mar'], [$view['results'][$first]['preview']['title'], $view['results'][$second]['preview']['title']]);
        $this->assertSame([['kind' => 'previews', 'key' => 'm1', 'books' => [['id' => $first, 'preview' => $view['results'][$first]['preview']],
            ['id' => $second, 'preview' => $view['results'][$second]['preview']]]]], $view['chat']['log']);
        $this->assertTrue(str_contains($this->sent[1]['body']['input'][0]['content'][0]['text'], 'O Mar'), 'the book filled in first is the second\'s example');
        $this->answers[] = ['status' => 200, 'body' => self::answer(['reply' => 'Troquei a série.', 'books' => [['book' => 2, 'preview' => ['seriesName' => 'A Saga'] + $book($second, 'O Mar', 2)]]])];
        $batch = self::body($call('POST', 'ai/conversations/find', ['kind' => 'batch', 'bookIds' => [$second, $first]]))['conversation'];
        $applied = self::body($call('POST', 'ai/conversations/act', ['id' => $batch['id'], 'action' => 'applied', 'books' => [$first, $second, 'other']]))['conversation']['view'];
        $this->assertSame([$first, $second], $applied['applied']);
        $view = self::body($call('POST', 'ai/conversations/act', ['id' => $batch['id'], 'action' => 'ask', 'text' => 'A Saga.']))['conversation']['view'];
        $this->assertSame(['A Saga', 'Mapas'], [$view['results'][$second]['preview']['seriesName'], end($view['chat']['log'])['before'][$second]['seriesName']]);
        $this->assertSame([$first], $view['applied'], 'a book the conversation changed can be applied again');

        // The reader's conversation is kept as the page has it.
        $saved = self::body($call('POST', 'ai/conversations/act', ['kind' => 'reader', 'bookIds' => [$first], 'action' => 'save',
            'entries' => [['key' => 'm1', 'who' => 'me', 'text' => 'Quem é Ada?'], ['key' => 'a1', 'who' => 'ai', 'reply' => 'A cartógrafa.', 'steps' => [], 'passages' => []]],
            'items' => [['role' => 'user', 'content' => 'Quem é Ada?'], ['role' => 'assistant', 'content' => 'A cartógrafa.']]]))['conversation'];
        $this->assertSame(['idle', 'A cartógrafa.'], [$saved['status'], $saved['view']['entries'][1]['reply']]);
        $listed = array_column(self::body($call('GET', 'ai/conversations'))['conversations'], null, 'kind');
        $this->assertSame(['ai', 'A cartógrafa.'], [$listed['reader']['summary']['who'], $listed['reader']['summary']['text']]);
        $this->assertSame(['Troquei a série.', 'Mudei de novo.'], [$listed['batch']['summary']['text'], $listed['metadata']['summary']['text']]);

        // Put away from the phone's bar: seen as they are, without opening them.
        $this->assertSame(400, $call('POST', 'ai/conversations/seen', ['ids' => 'all'])->status);
        $this->assertSame(200, $call('POST', 'ai/conversations/seen', ['ids' => array_column($listed, 'id')])->status);
        foreach (self::body($call('GET', 'ai/conversations'))['conversations'] as $one) {
            $this->assertTrue($one['seenAt'] >= $one['updatedAt'], 'seen as it is');
        }
    }

    public function testReopeningAnEditKeepsTheLastWorkWhenProgressClears(): void
    {
        $work = Work::for('edit');
        $this->assertTrue($work->outdated(['who' => 'ai', 'text' => 'Done.', 'v' => 2]));
        $this->assertFalse($work->outdated(['drawn' => 3]));
        $this->assertFalse($work->outdated(['sets' => 1, 'v' => 2]));
        foreach ([['one'], ['one', 'two']] as $ids) {
            $books = array_map(static fn (string $id): array => ['id' => $id, 'metadata' => ['title' => $id]], $ids);
            $input = ['bookIds' => $ids, 'books' => $books, 'metadata' => $books[0]['metadata'], 'titles' => $ids];
            // A request for a plan has no chat entry at this point.
            $state = $work->act($work->fresh($input), 'generate', ['part' => 'covers', 'planOnly' => true, 'sets' => 1, 'versions' => 3] + $input);
            $this->assertSame('covers', $state['meta']['progress']['part']);
            $this->assertSame('covers', $work->view($state)['part']);
            $state = $work->stop($state);
            $this->assertSame([], $state['meta']['progress']);
            $this->assertSame('covers', $state['meta']['summary']['part']);
            $this->assertFalse($work->outdated($state['meta']['summary']));
            $state = $work->act($state, 'generate', ['part' => 'data', 'order' => $ids, 'prompt' => 'Fill these in.']);
            $this->assertSame('data', $state['meta']['progress']['part']);
            $state = $work->stop($state);
            $this->assertSame('data', $state['meta']['summary']['part']);
            $this->assertSame('data', $work->view($state)['part']);
        }
    }

    public function testDetailsAndCoversAreOneConversationAndEachBookIsResearchedOnce(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $first = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'One', 'identifier' => 'urn:uuid:one']));
        $second = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Two', 'identifier' => 'urn:uuid:two', 'text' => 'Another text.']));
        $image = static fn (array $color): array => ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(1024, 1536, $color))]]])];
        $ok = ['status' => 200, 'body' => self::answer(['verdict' => 'ok', 'problems' => [], 'fix' => '', 'note' => 'Certo.'])];
        $worker = new App($this->root, fn (): int => $this->now);
        $worker->openAiPost = $app->openAiPost;
        $worker->jobProcess = static fn (string $id, string $token): bool => false;
        $app->jobProcess = fn (string $id, string $token): bool => (new Jobs($worker))->work($id, $token);
        $book = static fn (string $id, string $title, int $index, ?string $brief): array => ['id' => $id, 'title' => $title, 'subtitle' => null, 'authors' => ['Ada Lovelace'],
            'sortAuthor' => 'Lovelace, Ada', 'language' => 'pt-BR', 'publisher' => null, 'publishedDate' => null, 'description' => '<p>Um.</p><p>Dois.</p>', 'tags' => ['Fantasia'],
            'isbn' => null, 'seriesName' => 'Mapas', 'seriesIndex' => $index, 'brief' => $brief];

        // One book: its details first, from what the page has now, which bring the research for its cover.
        $this->answers[] = ['status' => 200, 'body' => self::answer(['books' => [$book($first, 'O Mapa', 1, 'Sea fantasy.')]])];
        $conversation = self::body($call('POST', 'ai/conversations/act', ['kind' => 'edit', 'bookIds' => [$first], 'part' => 'data', 'action' => 'generate',
            'prompt' => 'Fill these in.', 'order' => [$first], 'drafts' => [$first => ['title' => 'One', 'seriesName' => 'Mapas']], 'uiLanguage' => 'pt-BR']))['conversation'];
        $view = $conversation['view'];
        $this->assertSame(['edit', 'idle', 'O Mapa', null], [$conversation['kind'], $conversation['status'], $view['data']['results'][$first]['preview']['title'], $view['covers']]);
        $this->assertSame('Mapas', $view['data']['results'][$first]['current']['seriesName'], 'the details as the page had them, not saved');
        $this->assertSame([['previews', 1]], array_map(static fn (array $entry): array => [$entry['kind'], $entry['at']], $view['data']['chat']['log']));
        $request = $this->sent[0]['body'];
        $this->assertTrue(str_contains($request['input'][0]['content'][0]['text'], "Series: Mapas"), 'with the series typed on the page');
        $this->assertTrue(str_contains($request['input'][0]['content'][0]['text'], 'Research this book for its cover too (brief).'));
        $this->assertTrue(str_contains($request['instructions'], CoverDesign::BRIEF_POINTS));
        $this->assertTrue(str_contains($request['instructions'], MetadataStandard::ABOUT_INSTRUCTIONS), 'the same About guidance with cover research');
        $this->assertSame(['type' => ['string', 'null']], $request['text']['format']['schema']['properties']['books']['items']['properties']['brief']);

        // Then its covers, from that research: nothing is searched for again.
        array_push($this->answers, ['status' => 200, 'body' => self::answer(['themes' => [['name' => 'A bússola', 'idea' => 'A compass rose.']]])], $image([10, 60, 40]), $ok);
        $view = self::body($call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'part' => 'covers', 'action' => 'generate', 'versions' => 1,
            'metadata' => array_diff_key($book($first, 'O Mapa', 1, null), ['id' => 1, 'brief' => 1]), 'uiLanguage' => 'pt-BR']))['conversation']['view'];
        $this->assertSame([], $this->answers);
        $this->assertTrue(str_contains($this->sent[1]['body']['input'][0]['content'][0]['text'], 'Research brief: Sea fantasy.'), 'the themes start from the details\' research');
        $this->assertSame(['done', 2], [$view['covers']['options'][0]['state'], $view['covers']['chat']['log'][0]['at']]);
        $this->assertSame('covers', $view['part']);
        $this->assertSame('covers', self::body($call('GET', 'ai/conversations'))['conversations'][0]['summary']['part']);

        // A message about the details goes on in the same conversation, after the covers.
        $this->answers[] = ['status' => 200, 'body' => self::answer(['reply' => 'Mudei o título.', 'books' => [['book' => 1, 'preview' => array_diff_key($book($first, 'O Mapa Antigo', 1, null), ['id' => 1, 'brief' => 1])]]])];
        $view = self::body($call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'part' => 'data', 'action' => 'ask', 'text' => 'Título antigo.',
            'prompt' => 'Fill these in.', 'drafts' => [$first => ['title' => 'O Mapa', 'publisher' => 'Casa']]]))['conversation']['view'];
        $this->assertSame([['previews', 1], ['user', 3], ['assistant', 4]], array_map(static fn (array $entry): array => [$entry['kind'], $entry['at']], $view['data']['chat']['log']));
        $this->assertTrue(str_contains($this->sent[4]['body']['input'][0]['content'][0]['text'], 'Casa'), 'the AI hears the fields edited by hand');
        $listed = self::body($call('GET', 'ai/conversations'))['conversations'][0];
        $this->assertSame(['edit', 'Mudei o título.', 1, false], [$listed['kind'], $listed['summary']['text'], count($listed['summary']['covers']), $listed['summary']['failed']]);
        $this->assertSame('data', $listed['summary']['part'], 'older thumbnails do not change the destination');
        $this->assertSame($conversation['id'], self::body($call('POST', 'ai/conversations/find', ['kind' => 'edit', 'bookIds' => [$first]]))['conversation']['id']);
        $used = $view['covers']['options'][0]['candidate']['id'];
        $this->assertSame($used, self::body($call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'part' => 'covers', 'action' => 'applied', 'candidate' => $used]))['conversation']['view']['covers']['applied']);
        $this->assertSame(400, $call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'applied', 'candidate' => $used])->status);
        $this->sent = [];

        // Two books: covers first, each book researched; then their details, with that research.
        $books = [['id' => $first, 'metadata' => ['title' => 'O Mapa', 'authors' => ['Ada Lovelace'], 'seriesName' => 'Mapas', 'seriesIndex' => 1]],
            ['id' => $second, 'metadata' => ['title' => 'O Mar', 'authors' => ['Ada Lovelace'], 'seriesName' => 'Mapas', 'seriesIndex' => 2]]];
        $plan = ['concept' => 'Maps.', 'typography' => 'Serif.', 'layout' => 'Top.', 'palette' => 'Blue.', 'technique' => 'Ink.', 'recurringElement' => 'A compass.', 'volumeMark' => 'Roman numerals.',
            'covers' => [['bookId' => $first, 'titleText' => 'O Mapa', 'subtitleText' => '', 'authorText' => 'Ada', 'volumeText' => 'I', 'motif' => 'A map.'],
                ['bookId' => $second, 'titleText' => 'O Mar', 'subtitleText' => '', 'authorText' => 'Ada', 'volumeText' => 'II', 'motif' => 'The sea.']]];
        array_push($this->answers, ['status' => 200, 'body' => self::answer(['brief' => 'Book two.', 'summary' => 'Dois.'])],
            ['status' => 200, 'body' => self::answer(['themes' => [['name' => 'Ilhas', 'idea' => 'One island per book.']]])],
            ['status' => 200, 'body' => self::answer($plan)], $image([10, 60, 40]), $ok, $image([10, 40, 60]), $ok);
        $series = self::body($call('POST', 'ai/conversations/act', ['kind' => 'edit', 'bookIds' => [$second, $first], 'part' => 'covers', 'action' => 'generate',
            'books' => $books, 'titles' => ['O Mapa (Mapas #1)', 'O Mar (Mapas #2)'], 'sets' => 1, 'uiLanguage' => 'pt-BR']))['conversation'];
        $this->assertSame([], $this->answers, 'the first book\'s research was kept with it');
        $this->assertSame([$first, $second], $series['view']['covers']['bookIds'], 'the first book of the page is every set\'s model');
        $this->assertSame(['done', 'done'], array_column(array_values($series['view']['covers']['sets'][0]['tiles']), 'state'));
        $byId = array_column(self::body($call('GET', 'ai/conversations'))['conversations'], null, 'id');
        $this->assertSame('covers', $byId[$series['id']]['summary']['part']);
        $this->assertSame('covers', $series['view']['part']);
        $this->assertSame(['text' => $this->sent[3]['body']['prompt']], self::body($call('POST', 'ai/conversations/prompt', ['id' => $series['id'], 'set' => 's1', 'book' => $first]))['sent']);
        array_push($this->answers, ['status' => 200, 'body' => self::answer(['books' => [array_diff_key($book($first, 'O Mapa', 1, null), ['brief' => 1])]])],
            ['status' => 200, 'body' => self::answer(['books' => [array_diff_key($book($second, 'O Mar', 2, null), ['brief' => 1])]])]);
        $view = self::body($call('POST', 'ai/conversations/act', ['id' => $series['id'], 'part' => 'data', 'action' => 'generate', 'prompt' => 'Fill these in.',
            'order' => [$first, $second], 'sets' => [$first => 'series:mapas', $second => 'series:mapas']]))['conversation']['view'];
        $this->assertSame(['O Mapa', 'O Mar'], [$view['data']['results'][$first]['preview']['title'], $view['data']['results'][$second]['preview']['title']]);
        $this->assertSame('data', $view['part']);
        $this->assertTrue(str_contains($this->sent[7]['body']['input'][0]['content'][0]['text'], "for its cover (context only: still check bibliographic facts):\nSea fantasy."));
        $this->assertTrue(str_contains($this->sent[8]['body']['input'][0]['content'][0]['text'], "for its cover (context only: still check bibliographic facts):\nBook two."));
        $this->assertFalse(isset($this->sent[8]['body']['text']['format']['schema']['properties']['books']['items']['properties']['brief']), 'nothing more to research');
    }

    public function testTheConversationAboutTheLibrarySeesOneLinePerBookAndChangesBooksOnlyWhenApplied(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $dom = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Dom Casmurro', 'authors' => ['Machado de Assis'], 'identifier' => 'urn:uuid:dom',
            'date' => '2002-05-01', 'language' => 'pt-BR', 'description' => '<p>Bentinho e Capitu.</p>', 'text' => 'Capítulo primeiro: do título.']));
        $this->now += 60;
        $bras = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Memórias Póstumas de Brás Cubas', 'authors' => ['Machado de Assis'],
            'identifier' => 'urn:uuid:bras', 'date' => '1881', 'language' => 'pt-BR', 'text' => 'Ao verme que primeiro roeu.']));
        $worker = new App($this->root, fn (): int => $this->now);
        $worker->openAiPost = $app->openAiPost;
        $worker->jobProcess = static fn (string $id, string $token): bool => false;
        $app->jobProcess = fn (string $id, string $token): bool => (new Jobs($worker))->work($id, $token);
        $books = new Books($app->pdo());
        $this->assertSame(null, self::body($call('POST', 'ai/conversations/find', ['kind' => 'library', 'bookIds' => []]))['conversation']);

        // The AI asks for one book's whole details, then answers with changes; only real changes to books of the library are kept.
        array_push($this->answers,
            ['status' => 200, 'body' => self::answer(['reply' => '', 'books' => [], 'changes' => [], 'lookup' => [1, 99]])],
            ['status' => 200, 'body' => self::answer(['reply' => 'Dom Casmurro saiu em 1899.', 'books' => [1, 2, 7], 'changes' => [
                ['book' => 1, 'field' => 'publishedDate', 'value' => '1899', 'values' => null],
                ['book' => 2, 'field' => 'publishedDate', 'value' => '1881', 'values' => null],
                ['book' => 1, 'field' => 'tags', 'value' => null, 'values' => ['romance', 'Romance', 'Ficção literária']],
                ['book' => 7, 'field' => 'title', 'value' => 'Outro', 'values' => null],
                ['book' => 2, 'field' => 'seriesIndex', 'value' => 'muitos', 'values' => null],
            ], 'lookup' => []])]);
        $conversation = self::body($call('POST', 'ai/conversations/act', ['kind' => 'library', 'bookIds' => [], 'action' => 'ask',
            'text' => 'Revise os anos de publicação.', 'uiLanguage' => 'pt-BR']))['conversation'];
        $view = $conversation['view'];
        $this->assertSame(['library', [], 'idle'], [$conversation['kind'], $conversation['bookIds'], $conversation['status']]);
        $this->assertSame(['user', 'look', 'assistant'], array_column($view['log'], 'kind'));
        $this->assertSame([$dom], $view['log'][1]['bookIds']);
        $answer = $view['log'][2];
        $this->assertSame([$dom, $bras], $answer['bookIds']);
        $this->assertSame([['bookId' => $dom, 'field' => 'publishedDate', 'from' => '2002-05-01', 'to' => '1899'],
            ['bookId' => $dom, 'field' => 'tags', 'from' => [], 'to' => ['Romance', 'Ficção literária']]], $answer['changes']);
        $this->assertSame(null, $answer['applied']);

        // One line per book, without the books' text or their About; the About only once asked for.
        $catalog = $this->sent[0]['body']['input'][0]['content'][0]['text'];
        $this->assertTrue(str_contains($catalog, "#1 \"Dom Casmurro\" — Machado de Assis; year 2002-05-01; lang pt-BR; no isbn;"), $catalog);
        $this->assertTrue(str_contains($catalog, '#2 "Memórias Póstumas de Brás Cubas" — Machado de Assis; year 1881; lang pt-BR; no isbn; no about;'), $catalog);
        foreach (['Bentinho', 'Capítulo primeiro', 'Ao verme'] as $text) {
            $this->assertFalse(str_contains(json_encode($this->sent[0]['body'], JSON_UNESCAPED_UNICODE), $text), $text . ' is not sent');
        }
        $instructions = $this->sent[0]['body']['instructions'];
        $this->assertTrue(str_contains($instructions, MetadataStandard::ABOUT_INSTRUCTIONS));
        $this->assertTrue(str_contains($instructions, 'Write description (the About text) only when the reader asks for it.'));
        $this->assertTrue(str_contains($instructions, 'Every value you write follows this standard') && !str_contains($instructions, 'Rewrite every field'));
        $this->assertTrue(str_contains($instructions, 'Dom Casmurro is 1899'), 'the original year');
        $details = json_encode($this->sent[1]['body']['input'], JSON_UNESCAPED_UNICODE);
        $this->assertTrue(str_contains($details, 'Bentinho e Capitu.') && !str_contains($details, 'Capítulo primeiro'), $details);
        $this->assertSame('2002-05-01', $books->get($dom)['metadata']['publishedDate'], 'nothing changes before it is applied');

        // Applied: saved in the books; once only; undone: back as they were.
        $key = $answer['key'];
        $view = self::body($call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'apply', 'key' => $key, 'changes' => [0, 1]]))['conversation']['view'];
        $this->assertSame([0, 1], $view['log'][2]['applied']);
        $this->assertFalse(array_key_exists('previous', $view['log'][2]));
        $this->assertSame(['1899', ['Romance', 'Ficção literária']], [$books->get($dom)['metadata']['publishedDate'], $books->get($dom)['metadata']['tags']]);
        $this->assertSame(409, $call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'apply', 'key' => $key])->status);
        $view = self::body($call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'undo', 'key' => $key]))['conversation']['view'];
        $this->assertSame([null, true], [$view['log'][2]['applied'], $view['log'][2]['undone']]);
        $this->assertSame(['2002-05-01', []], [$books->get($dom)['metadata']['publishedDate'], $books->get($dom)['metadata']['tags']]);
        $this->assertSame(400, $call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'apply', 'key' => 'm1'])->status);

        // A field changed again since it was applied is left as it is now.
        self::body($call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'apply', 'key' => $key, 'changes' => [0, 1]]));
        $metadata = $books->get($dom)['metadata'];
        \Foliore\Api\LibraryController::editorFor($app)->updateMetadata($dom, ['tags' => ['Clássico']] + $metadata);
        self::body($call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'undo', 'key' => $key]));
        $this->assertSame(['2002-05-01', ['Clássico']], [$books->get($dom)['metadata']['publishedDate'], $books->get($dom)['metadata']['tags']]);
        self::body($call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'apply', 'key' => $key, 'changes' => [0]]));

        // The next message: the AI knows what was applied; after three looks it must answer.
        $this->sent = [];
        array_push($this->answers,
            ['status' => 200, 'body' => self::answer(['reply' => '', 'books' => [], 'changes' => [], 'lookup' => [2]])],
            ['status' => 200, 'body' => self::answer(['reply' => '', 'books' => [], 'changes' => [], 'lookup' => [2]])],
            ['status' => 200, 'body' => self::answer(['reply' => '', 'books' => [], 'changes' => [], 'lookup' => [1]])],
            ['status' => 200, 'body' => self::answer(['reply' => 'Você gosta de **Machado**.', 'books' => [2], 'changes' => [], 'lookup' => []])]);
        $view = self::body($call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'ask', 'text' => 'Do que eu gosto?']))['conversation']['view'];
        $this->assertSame(['user', 'look', 'assistant', 'user', 'look', 'look', 'look', 'assistant'], array_column($view['log'], 'kind'));
        $this->assertTrue(str_contains(json_encode($this->sent[0]['body']['input'], JSON_UNESCAPED_UNICODE), 'The reader applied 1 of these 2 changes'));
        $this->assertFalse(str_contains(json_encode($this->sent[2]['body']['input']), 'Answer now'));
        $this->assertTrue(str_contains(json_encode($this->sent[3]['body']['input']), 'Answer now'));
        $listed = array_column(self::body($call('GET', 'ai/conversations'))['conversations'], null, 'kind')['library'];
        $this->assertSame(['Revise os anos de publicação.', 'ai', 'Você gosta de **Machado**.'], [$listed['summary']['title'], $listed['summary']['who'], $listed['summary']['text']]);

        // A message the AI could not answer goes back to the box, with what it looked up for it.
        array_push($this->answers, ['status' => 200, 'body' => self::answer(['reply' => '', 'books' => [], 'changes' => [], 'lookup' => [1]])],
            ['status' => 401, 'body' => '{"error":{"message":"Incorrect API key"}}']);
        $view = self::body($call('POST', 'ai/conversations/act', ['id' => $conversation['id'], 'action' => 'ask', 'text' => 'E o próximo?']))['conversation']['view'];
        $this->assertSame(8, count($view['log']));
        $this->assertSame(['E o próximo?', 'ai_key_rejected'], [$view['returned']['text'], $view['chatError']['code']]);

        // A device (Foliore for Kindle) talks in it, in a process of the server's for its token, and applies nothing.
        $code = self::body($call('POST', 'devices/code', []))['code']['value'];
        $token = self::body($this->request($app, 'POST', 'auth/device', ['code' => $code, 'name' => 'Kindle'], [], [], '198.51.100.20'))['token'];
        $device = fn (array $body): \Foliore\Http\Response => $this->request($app, 'POST', 'ai/conversations/act', $body, [], ['Authorization' => 'Bearer ' . $token], '198.51.100.20');
        $this->answers[] = ['status' => 200, 'body' => self::answer(['reply' => 'O **Dom Casmurro**.', 'books' => [1], 'changes' => [], 'lookup' => []])];
        $asked = $device(['id' => $conversation['id'], 'action' => 'ask', 'text' => 'Qual eu leio agora?', 'uiLanguage' => 'pt-BR']);
        $this->assertSame(200, $asked->status, $asked->body);
        $view = self::body($asked)['conversation']['view'];
        $this->assertSame([['user', 'Qual eu leio agora?'], ['assistant', 'O **Dom Casmurro**.']], array_map(static fn (array $entry): array => [$entry['kind'], $entry['text']], array_slice($view['log'], 8)));
        $this->assertSame([$dom], $view['log'][9]['bookIds']);
        foreach ([['id' => $conversation['id'], 'action' => 'undo', 'key' => $key], ['id' => $conversation['id'], 'action' => 'apply', 'key' => $key],
            ['kind' => 'covers', 'bookIds' => [$dom], 'action' => 'generate'], ['kind' => 'library', 'bookIds' => [], 'action' => 'save', 'entries' => [], 'items' => []]] as $body) {
            $refused = $device($body);
            $this->assertSame([403, 'not_for_devices'], [$refused->status, self::errorCode($refused)], json_encode($body));
        }
        $this->assertSame('1899', $books->get($dom)['metadata']['publishedDate'], 'still applied');
        $saved = $device(['kind' => 'reader', 'bookIds' => [$dom], 'action' => 'save', 'entries' => [['who' => 'me', 'text' => 'Quem é Capitu?'], ['who' => 'ai', 'reply' => 'A vizinha.']],
            'items' => [['role' => 'user', 'content' => 'Quem é Capitu?'], ['role' => 'assistant', 'content' => 'A vizinha.']]]);
        $this->assertSame(['reader', 'A vizinha.'], [self::body($saved)['conversation']['kind'], self::body($saved)['conversation']['view']['entries'][1]['reply']]);

        // Found again as the newest about the library; a new one starts empty.
        $this->assertSame($conversation['id'], self::body($call('POST', 'ai/conversations/find', ['kind' => 'library', 'bookIds' => []]))['conversation']['id']);
    }

    public function testSingleBookCoverCanBePlannedReviewedAndInspected(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'O Mapa', 'identifier' => 'urn:uuid:plan-one']));
        $image = static fn (array $color): array => ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(1024, 1536, $color))]]])];
        $ok = ['status' => 200, 'body' => self::answer(['verdict' => 'ok', 'problems' => [], 'fix' => '', 'note' => 'Tudo certo.'])];
        $worker = new App($this->root, fn (): int => $this->now);
        $worker->openAiPost = $app->openAiPost;
        $worker->jobProcess = static fn (string $id, string $token): bool => false;
        $app->jobProcess = fn (string $id, string $token): bool => (new Jobs($worker))->work($id, $token);
        $meta = ['title' => 'O Mapa', 'authors' => ['Ada Lovelace']];
        $blueprint = static fn (string $name, string $idea, string $palette): array => [
            'name' => $name,
            'idea' => $idea,
            'composition' => 'Diagonal macro crop with top negative space.',
            'typography' => 'Bold condensed serif in upper third.',
            'interaction' => "The O frames the compass in {$name}.",
            'palette' => $palette,
            'technique' => 'Layered gouache with crisp screenprint accents.',
            'scene' => "A vivid scene for {$name} rendered edge-to-edge.",
        ];

        // Plan only: researches and chooses themes, then pauses in state 'planned' with zero image calls and no chat log yet.
        array_push(
            $this->answers,
            ['status' => 200, 'body' => self::answer(['brief' => 'A maritime mystery.', 'summary' => 'Mistério marítimo.'])],
            ['status' => 200, 'body' => self::answer(['themes' => [
                $blueprint('Farol Partido', 'A fractured lighthouse beam.', 'Deep indigo #102030, electric amber #ffaa22, bone #f4efe6.'),
                $blueprint('Bússola de Sal', 'Salt-crusted compass needle.', 'Charcoal #181a1f, cyan #00d4ff, crimson #c81d25.'),
            ]])],
        );
        $conversation = self::body($call('POST', 'ai/conversations/act', [
            'kind' => 'covers', 'bookIds' => [$bookId], 'action' => 'generate',
            'metadata' => $meta, 'versions' => 2, 'tags' => ['editorial', 'neon'], 'ratio' => '1:1', 'planOnly' => true, 'uiLanguage' => 'pt-BR',
        ]))['conversation'];
        $view = $conversation['view'];
        $this->assertSame([], $this->answers);
        $this->assertSame(null, $view['chat'], 'planning only does not clutter chat before drawing');
        $this->assertSame(2, count($view['options']));
        $this->assertSame(['planned', 'planned'], array_column($view['options'], 'state'));
        $this->assertSame([true, true], array_column($view['options'], 'planOnly'));
        $this->assertSame([], array_filter($this->sent, static fn (array $req): bool => str_contains($req['url'], '/images/')), 'zero image API calls while planning');

        // Replan only the first planned option: feeds the replaced concept into drawn so it diverges; leaves the second untouched.
        $this->answers[] = ['status' => 200, 'body' => self::answer(['themes' => [
            $blueprint('Carta Submersa', 'A flooded parchment chart seen from above.', 'Midnight teal #0a2a36, coral #ff5e5b, cream #faf4e8.'),
        ]])];
        $view = self::body($call('POST', 'ai/conversations/act', [
            'id' => $conversation['id'], 'action' => 'replan', 'key' => 'r1-0',
        ]))['conversation']['view'];
        $this->assertSame([], $this->answers);
        $replanPrompt = end($this->sent)['body']['input'][0]['content'][0]['text'];
        $this->assertTrue(str_contains($replanPrompt, 'Farol Partido'), 'rejected concept is passed to avoid repeating it');
        $this->assertTrue(str_contains($replanPrompt, 'Typography: Bold condensed serif'));
        $this->assertTrue(str_contains($replanPrompt, 'The O frames the compass in Farol Partido.'));
        $this->assertTrue(str_contains($replanPrompt, 'A square 1:1 format'));
        $this->assertTrue(str_contains($replanPrompt, 'Bússola de Sal'), 'sibling planned concept is passed so they stay distinct');
        $this->assertSame(['Carta Submersa', 'Bússola de Sal'], [$view['options'][0]['theme']['name'], $view['options'][1]['theme']['name']]);

        // Discard the second planned option cleanly without touching chat.
        $view = self::body($call('POST', 'ai/conversations/act', [
            'id' => $conversation['id'], 'action' => 'discard-planned', 'key' => 'r1-1',
        ]))['conversation']['view'];
        $this->assertSame(['r1-0'], array_column($view['options'], 'key'));
        $this->assertSame(null, $view['chat']);

        // Approve & draw the remaining planned option: logs into chat, draws the exact blueprint, and serves verbatim sent prompt on demand.
        $sentBeforeDraw = count($this->sent);
        array_push($this->answers, $image([20, 80, 90]), $ok);
        $view = self::body($call('POST', 'ai/conversations/act', [
            'id' => $conversation['id'], 'action' => 'draw-planned', 'key' => 'r1-0',
        ]))['conversation']['view'];
        $this->assertSame([], $this->answers);
        $this->assertSame(['done', false, true], [$view['options'][0]['state'], $view['options'][0]['planOnly'], $view['options'][0]['sent'] ?? false]);
        $this->assertTrue(is_array($view['chat']));
        $drawRequest = $this->sent[$sentBeforeDraw];
        $this->assertSame('https://api.openai.com/v1/images/generations', $drawRequest['url']);
        $this->assertTrue(str_contains($drawRequest['body']['prompt'], 'Carta Submersa'));
        $this->assertTrue(str_contains($drawRequest['body']['prompt'], 'The O frames the compass in Carta Submersa.'));
        $this->assertTrue(str_contains($drawRequest['body']['prompt'], 'A square 1:1 format'));
        $this->assertTrue(str_contains($this->sent[$sentBeforeDraw + 1]['body']['input'][0]['content'][1]['text'], 'The O frames the compass in Carta Submersa.'));
        $sent = self::body($call('POST', 'ai/conversations/prompt', ['id' => $conversation['id'], 'option' => 'r1-0']))['sent'];
        $this->assertSame($drawRequest['body']['prompt'], $sent['text']);

        // Single-book Edit conversation also serves option prompt lazily via ai/conversations/prompt.
        $this->sent = [];
        array_push(
            $this->answers,
            ['status' => 200, 'body' => self::answer(['themes' => [$blueprint('Maré Alta', 'Rising tide over stone steps.', 'Slate #22303c, ivory #f7f4ec.')]])],
            $image([40, 50, 60]),
            $ok,
        );
        $edit = self::body($call('POST', 'ai/conversations/act', [
            'kind' => 'edit', 'bookIds' => [$bookId], 'part' => 'covers', 'action' => 'generate',
            'metadata' => $meta, 'versions' => 1, 'uiLanguage' => 'pt-BR',
        ]))['conversation'];
        $this->assertTrue($edit['view']['covers']['options'][0]['sent'] ?? false);
        $editPrompt = self::body($call('POST', 'ai/conversations/prompt', ['id' => $edit['id'], 'option' => 'r1-0']))['sent'];
        $this->assertSame($this->sent[1]['body']['prompt'], $editPrompt['text']);
    }

    public function testSeriesCoverSetCanBePlannedReviewedAndDrawnFromApprovedPlan(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $first = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'One', 'identifier' => 'urn:uuid:splan-one']));
        $second = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Two', 'identifier' => 'urn:uuid:splan-two', 'text' => 'Another text.']));
        $image = static fn (array $color): array => ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(1024, 1536, $color))]]])];
        $ok = ['status' => 200, 'body' => self::answer(['verdict' => 'ok', 'problems' => [], 'fix' => '', 'note' => 'Certo.'])];
        $worker = new App($this->root, fn (): int => $this->now);
        $worker->openAiPost = $app->openAiPost;
        $worker->jobProcess = static fn (string $id, string $token): bool => false;
        $app->jobProcess = fn (string $id, string $token): bool => (new Jobs($worker))->work($id, $token);
        $books = [
            ['id' => $first, 'metadata' => ['title' => 'O Mapa', 'authors' => ['Ada Lovelace'], 'seriesName' => 'Mapas', 'seriesIndex' => 1]],
            ['id' => $second, 'metadata' => ['title' => 'O Mar', 'authors' => ['Ada Lovelace'], 'seriesName' => 'Mapas', 'seriesIndex' => 2]],
        ];
        $makePlan = static fn (string $concept, string $colorOne, string $colorTwo): array => [
            'concept' => $concept,
            'shelfArc' => 'Shifts from nocturnal ink to sunlit vermilion across volumes.',
            'typography' => 'High-contrast serif title with wide tracking.',
            'layout' => 'Distinct composition per book with shared margin rhythm.',
            'palette' => "Editorial palette anchored in {$colorOne} and {$colorTwo}.",
            'technique' => 'Matte screenprint with gouache texture.',
            'recurringElement' => 'none',
            'volumeMark' => 'none',
            'covers' => [
                ['bookId' => $first, 'titleText' => 'O Mapa', 'subtitleText' => '', 'authorText' => 'Ada Lovelace', 'volumeText' => '',
                    'palette' => "Deep ground {$colorOne}, cream #f5efe6.", 'composition' => 'Asymmetric upper title.', 'motif' => 'A folding chart.', 'interaction' => 'The M follows a map fold.', 'scene' => 'A dramatic sea chart folding into waves.'],
                ['bookId' => $second, 'titleText' => 'O Mar', 'subtitleText' => '', 'authorText' => 'Ada Lovelace', 'volumeText' => '',
                    'palette' => "Bold ground {$colorTwo}, ink #111318.", 'composition' => 'Panoramic horizon split.', 'motif' => 'A lighthouse horizon.', 'interaction' => 'The O frames the beacon.', 'scene' => 'A sunlit sea cut by a sharp vermilion cliff.'],
            ],
        ];

        // Plan only: runs research, themes and plan, exposes plan in view, pauses in state 'planned' with zero image calls.
        array_push(
            $this->answers,
            ['status' => 200, 'body' => self::answer(['brief' => 'Book one brief.', 'summary' => 'Um.'])],
            ['status' => 200, 'body' => self::answer(['brief' => 'Book two brief.', 'summary' => 'Dois.'])],
            ['status' => 200, 'body' => self::answer(['themes' => [['name' => 'Cartas Náuticas', 'idea' => 'Nautical brass charts.']]])],
            ['status' => 200, 'body' => self::answer($makePlan('Initial nautical concept.', '#0e1f2f', '#d94826'))],
        );
        $conversation = self::body($call('POST', 'ai/conversations/act', [
            'kind' => 'series-covers', 'bookIds' => [$first, $second], 'action' => 'generate',
            'books' => $books, 'titles' => ['O Mapa', 'O Mar'], 'sets' => 1, 'ratio' => '1:1', 'planOnly' => true, 'uiLanguage' => 'pt-BR',
        ]))['conversation'];
        $set = $conversation['view']['sets'][0];
        $this->assertSame([], $this->answers);
        $this->assertSame(null, $conversation['view']['chat']);
        $this->assertSame([true, 'planned', 'planned', 'Initial nautical concept.'], [
            $set['planOnly'], $set['tiles'][$first]['state'], $set['tiles'][$second]['state'], $set['plan']['concept'] ?? null,
        ]);
        $this->assertSame([], array_filter($this->sent, static fn (array $req): bool => str_contains($req['url'], '/images/')));

        // Replan s1: passes rejected theme into drawn and creates a fresh plan without drawing images.
        $sentBeforeReplan = count($this->sent);
        array_push(
            $this->answers,
            ['status' => 200, 'body' => self::answer(['themes' => [['name' => 'Horizontes Elétricos', 'idea' => 'Electric coastal geometry.']]])],
            ['status' => 200, 'body' => self::answer($makePlan('Electric coastal geometry.', '#14213d', '#e63946'))],
        );
        $view = self::body($call('POST', 'ai/conversations/act', [
            'id' => $conversation['id'], 'action' => 'replan', 'set' => 's1',
        ]))['conversation']['view'];
        $this->assertSame([], $this->answers);
        $this->assertTrue(str_contains($this->sent[$sentBeforeReplan]['body']['input'][0]['content'][0]['text'], 'Cartas Náuticas'));
        $history = $this->sent[$sentBeforeReplan]['body']['input'][0]['content'][0]['text'];
        $this->assertTrue(str_contains($history, 'Typography: High-contrast serif'));
        $this->assertTrue(str_contains($history, 'Composition: Distinct composition'));
        $this->assertTrue(str_contains($history, 'A square 1:1 format'));
        $plan = $this->sent[$sentBeforeReplan + 1]['body'];
        $this->assertTrue(str_contains($plan['input'][0]['content'][0]['text'], 'A square 1:1 format'));
        $this->assertTrue(in_array('interaction', $plan['text']['format']['schema']['properties']['covers']['items']['required'], true));
        $this->assertSame(['Horizontes Elétricos', 'Electric coastal geometry.', 'planned'], [
            $view['sets'][0]['theme']['name'], $view['sets'][0]['plan']['concept'], $view['sets'][0]['tiles'][$first]['state'],
        ]);

        // Approve & draw s1: reuses the approved plan (no extra cover-plan call!) and draws Cover 1 -> Cover 2.
        $sentBeforeDraw = count($this->sent);
        array_push($this->answers, $image([20, 40, 80]), $ok, $image([180, 40, 50]), $ok);
        $view = self::body($call('POST', 'ai/conversations/act', [
            'id' => $conversation['id'], 'action' => 'draw-planned', 'set' => 's1',
        ]))['conversation']['view'];
        $this->assertSame([], $this->answers);
        $this->assertSame([false, 'done', 'done'], [
            $view['sets'][0]['planOnly'], $view['sets'][0]['tiles'][$first]['state'], $view['sets'][0]['tiles'][$second]['state'],
        ]);
        $this->assertTrue(is_array($view['chat']));
        $drawCalls = array_slice($this->sent, $sentBeforeDraw);
        $this->assertSame([
            'https://api.openai.com/v1/images/generations',
            'https://api.openai.com/v1/responses',
            'https://api.openai.com/v1/images/edits',
            'https://api.openai.com/v1/responses',
        ], array_column($drawCalls, 'url'), 'draws directly from approved plan without re-planning');
        $this->assertTrue(str_contains($drawCalls[0]['body']['prompt'], 'Electric coastal geometry.'));
        $this->assertTrue(str_contains($drawCalls[0]['body']['prompt'], 'The M follows a map fold.'));
        $this->assertFalse(str_contains($drawCalls[0]['body']['prompt'], 'Mapas'), 'the series name is not printable copy');
        $this->assertFalse(str_contains($drawCalls[2]['body']['prompt'], 'Mapas'));
        $this->assertFalse(str_contains($drawCalls[0]['body']['prompt'], 'The O frames the beacon.'));
        $this->assertTrue(str_contains($drawCalls[1]['body']['input'][0]['content'][1]['text'], 'The M follows a map fold.'));
        $this->assertTrue(str_contains($drawCalls[2]['body']['prompt'], 'The O frames the beacon.'));
        $this->assertFalse(str_contains($drawCalls[2]['body']['prompt'], 'The M follows a map fold.'));

        // Generate a second planned set (s2) and discard it cleanly while leaving s1 intact.
        array_push(
            $this->answers,
            ['status' => 200, 'body' => self::answer(['themes' => [['name' => 'Faróis Antigos', 'idea' => 'Old lighthouses.']]])],
            ['status' => 200, 'body' => self::answer($makePlan('Old lighthouses.', '#1a1a1a', '#c9a227'))],
        );
        $view = self::body($call('POST', 'ai/conversations/act', [
            'id' => $conversation['id'], 'action' => 'generate', 'sets' => 1, 'planOnly' => true,
        ]))['conversation']['view'];
        $this->assertSame(['s2', 's1'], array_column($view['sets'], 'key'));
        $view = self::body($call('POST', 'ai/conversations/act', [
            'id' => $conversation['id'], 'action' => 'discard-planned', 'set' => 's2',
        ]))['conversation']['view'];
        $this->assertSame(['s1'], array_column($view['sets'], 'key'));
    }

    public function testPreviousArtDirectionIsBoundedAndKeepsTheLatestDistinctIdeas(): void
    {
        $old = ['name' => 'Ink', 'idea' => 'Earlier idea'];
        $recent = ['name' => 'INK', 'idea' => 'Fresh idea', 'typography' => str_repeat('ã', 250), 'interaction' => ['malformed']];
        $drawn = CoverDesign::drawnThemes(['Glass', $old, ...array_fill(0, 30, null), $recent]);
        $this->assertSame(['Glass', 'INK'], array_column($drawn, 'name'));
        $this->assertSame('Fresh idea', $drawn[1]['idea']);
        $this->assertSame(160, mb_strlen($drawn[1]['typography']));
        $this->assertFalse(isset($drawn[1]['interaction']));
        $names = array_map('strval', range(1, 100));
        $this->assertSame(array_slice($names, -CoverDesign::MAX_THEMES_DRAWN), array_column(CoverDesign::drawnThemes($names), 'name'));
    }

    public function testCoverCombinationFromDescriptionIsAnExplicitTextOnlyDraft(): void
    {
        [, , , $call] = $this->withKey();
        $route = 'ai/cover-preset-from-description';
        foreach (['   ', str_repeat('字', 501)] as $invalid) {
            $this->assertSame(400, $call('POST', $route, ['description' => $invalid])->status);
        }
        $this->assertSame([], $this->sent);
        $draft = ['name' => 'Pedra lunar', 'tags' => ['incised', 'orbit', 'incised', 'bogus', 'minimal', 'classic', 'neon', 'noir'],
            'notes' => 'As curvas incisas do título seguem a órbita.'];
        $this->answers[] = ['status' => 200, 'body' => self::answer($draft)];
        $result = self::body($call('POST', $route, ['description' => '  宇宙の本  ', 'uiLanguage' => 'pt-BR', 'metadata' => ['title' => 'Private']]));
        $draft['tags'] = ['incised', 'orbit', 'minimal', 'classic', 'neon'];
        $this->assertSame($draft, $result['draft']);
        $this->assertSame(1, count($this->sent));
        $request = $this->sent[0]['body'];
        $this->assertFalse(isset($request['tools']));
        $this->assertSame([['type' => 'input_text', 'text' => "Interface language: pt-BR\nDescription: 宇宙の本"]], $request['input'][0]['content']);
        $this->assertSame(array_keys(CoverDesign::TAGS), $request['text']['format']['schema']['properties']['tags']['items']['enum']);
        $this->assertSame([], self::body($call('GET', 'ai/cover-presets'))['presets']['items']);

        // A generated name can collide with a saved combination. Saving the draft keeps both.
        $save = ['action' => 'save', 'createOnly' => true] + $draft;
        $original = self::body($call('POST', 'ai/cover-presets', $save))['preset'];
        $second = self::body($call('POST', 'ai/cover-presets', ['name' => 'pedra lunar', 'notes' => 'Edited.'] + $save));
        $this->assertSame('pedra lunar (2)', $second['preset']['name']);
        $this->assertSame($original, $second['presets']['items'][1]);
        $this->answers[] = ['status' => 200, 'body' => self::answer(['tags' => ['orbit', 'orbit']] + $draft)];
        $this->assertSame('ai_request_failed', self::errorCode($call('POST', $route, ['description' => 'blue'])));
    }

    public function testCoverStylePresetsCanBeEditedDistilledAndSavedByChatAgent(): void
    {
        [$app, $cookies, $csrf, $call] = $this->withKey();
        $first = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'O Mapa', 'identifier' => 'urn:uuid:preset-one']));
        $second = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'O Mar', 'identifier' => 'urn:uuid:preset-two', 'text' => 'Another text.']));
        $image = static fn (array $color): array => ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode(self::jpeg(1024, 1536, $color))]]])];
        $ok = ['status' => 200, 'body' => self::answer(['verdict' => 'ok', 'problems' => [], 'fix' => '', 'note' => 'Certo.'])];
        $worker = new App($this->root, fn (): int => $this->now);
        $worker->openAiPost = $app->openAiPost;
        $worker->jobProcess = static fn (string $id, string $token): bool => false;
        $app->jobProcess = fn (string $id, string $token): bool => (new Jobs($worker))->work($id, $token);

        // 1. CRUD for editable style combinations (including customising/hiding/restoring built-ins).
        $this->assertSame(['items' => [], 'hidden' => []], self::body($call('GET', 'ai/cover-presets'))['presets']);
        $saved = self::body($call('POST', 'ai/cover-presets', [
            'action' => 'save', 'name' => 'Ficção Neon', 'tags' => ['editorial', 'pulp', 'neon', 'invalid_tag'], 'notes' => 'Acabamento fosco limpo, sem moldura.',
        ]));
        $presetId = $saved['preset']['id'];
        $this->assertSame(['Ficção Neon', ['editorial', 'pulp', 'neon'], 'Acabamento fosco limpo, sem moldura.'], [
            $saved['preset']['name'], $saved['preset']['tags'], $saved['preset']['notes'],
        ]);
        // Edit existing preset by id + replace a built-in starter.
        $updated = self::body($call('POST', 'ai/cover-presets', [
            'action' => 'save', 'id' => $presetId, 'replacesBuiltin' => 'swiss', 'name' => 'Ficção Neon Pro', 'tags' => ['editorial', 'neon'], 'notes' => 'Tipografia condensada forte.',
        ]));
        $this->assertSame([$presetId, 'Ficção Neon Pro', ['swiss']], [$updated['preset']['id'], $updated['preset']['name'], $updated['presets']['hidden']]);
        // Hide a built-in, restore defaults, and delete custom preset.
        $hidden = self::body($call('POST', 'ai/cover-presets', ['action' => 'delete', 'id' => 'builtin:noir']))['presets'];
        $this->assertSame(['swiss', 'noir'], $hidden['hidden']);
        $hidden = self::body($call('POST', 'ai/cover-presets', ['action' => 'delete', 'id' => 'builtin:tarotCard']))['presets'];
        $this->assertSame(['swiss', 'noir', 'tarotCard'], $hidden['hidden']);
        $restored = self::body($call('POST', 'ai/cover-presets', ['action' => 'restore']))['presets'];
        $this->assertSame([], $restored['hidden']);
        $deleted = self::body($call('POST', 'ai/cover-presets', ['action' => 'delete', 'id' => $presetId]))['presets'];
        $this->assertSame([], $deleted['items']);
        $this->assertSame(400, $call('POST', 'ai/cover-presets', ['action' => 'save', 'name' => 'Empty', 'tags' => [], 'notes' => ''])->status);

        // 2. Single-book cover: AI distils a reusable style preset from the drawn cover, and cover chat auto-saves presets when asked.
        array_push(
            $this->answers,
            ['status' => 200, 'body' => self::answer(['brief' => 'A maritime mystery.', 'summary' => 'Mistério marítimo.'])],
            ['status' => 200, 'body' => self::answer(['themes' => [[
                'name' => 'Farol Neon', 'idea' => 'A lighthouse cutting dark mist.',
                'composition' => 'Diagonal crop.', 'typography' => 'Bold grotesk display.',
                'palette' => 'Obsidian #0f1218, electric cyan #00e5ff.', 'technique' => 'Painterly matte gouache with neon glow.',
                'scene' => 'A glowing lighthouse beam over dark waves.',
            ]]])],
            $image([15, 25, 40]),
            $ok,
        );
        $conv = self::body($call('POST', 'ai/conversations/act', [
            'kind' => 'covers', 'bookIds' => [$first], 'action' => 'generate',
            'metadata' => ['title' => 'O Mapa', 'authors' => ['Ada Lovelace']],
            'versions' => 1, 'tags' => ['editorial', 'pulp', 'painterly', 'neon'], 'notes' => 'Sem moldura, contraste forte.', 'uiLanguage' => 'pt-BR',
        ]))['conversation'];
        $this->assertSame([], $this->answers);

        // Distil a reusable style preset draft from the drawn cover (ai/cover-preset-from-cover).
        $sentBeforeDistill = count($this->sent);
        $this->answers[] = ['status' => 200, 'body' => self::answer([
            'name' => 'Pulp Neon Fosco',
            'tags' => ['editorial', 'pulp', 'painterly', 'neon'],
            'notes' => 'Guache fosco de alto contraste com acentos neon e tipografia grotesca ousada, sem molduras.',
        ])];
        $distilled = self::body($call('POST', 'ai/cover-preset-from-cover', [
            'id' => $conv['id'], 'option' => 'r1-0', 'uiLanguage' => 'pt-BR',
        ]))['draft'];
        $this->assertSame('Pulp Neon Fosco', $distilled['name']);
        $distillContent = $this->sent[$sentBeforeDistill]['body']['input'][0]['content'];
        $this->assertTrue(str_contains($distillContent[0]['text'], 'Sem moldura, contraste forte.'));
        $this->assertTrue(str_contains($distillContent[0]['text'], 'Painterly matte gouache with neon glow.'));
        $this->assertSame('input_image', $distillContent[1]['type'] ?? null, 'attaches cover preview for visual distillation');

        // Ask the cover chat agent to create & save a new preset from what worked: auto-saved to Settings and shown in chat log.
        $this->answers[] = ['status' => 200, 'body' => self::answer([
            'reply' => 'Salvei a combinação Editorial Neon Noturno nos seus estilos.',
            'redraw' => [],
            'preset' => [
                'name' => 'Editorial Neon Noturno',
                'tags' => ['editorial', 'painterly', 'neon'],
                'notes' => 'Clima noturno de alto contraste, acabamento fosco limpo e títulos fortes sem bordas.',
            ],
        ])];
        $chatView = self::body($call('POST', 'ai/conversations/act', [
            'id' => $conv['id'], 'action' => 'ask', 'text' => 'Adorei a versão 1! Salva esse estilo como Editorial Neon Noturno.',
        ]))['conversation']['view'];
        $lastReply = end($chatView['chat']['log']);
        $this->assertSame('Editorial Neon Noturno', $lastReply['preset']['name'] ?? null);
        $this->assertTrue(is_string($lastReply['preset']['id'] ?? null) && str_starts_with($lastReply['preset']['id'], 'p_'));
        $stored = self::body($call('GET', 'ai/cover-presets'))['presets']['items'];
        $this->assertSame(['Editorial Neon Noturno'], array_column($stored, 'name'));

        // 3. Series cover chat agent can also create & save presets directly into the account.
        $books = [
            ['id' => $first, 'metadata' => ['title' => 'O Mapa', 'authors' => ['Ada Lovelace'], 'seriesName' => 'Mapas', 'seriesIndex' => 1]],
            ['id' => $second, 'metadata' => ['title' => 'O Mar', 'authors' => ['Ada Lovelace'], 'seriesName' => 'Mapas', 'seriesIndex' => 2]],
        ];
        $plan = [
            'concept' => 'Clean ink editorial collection.', 'shelfArc' => 'Dark to light.', 'typography' => 'High-contrast serif.',
            'layout' => 'Distinct per book.', 'palette' => 'Ink and vermilion.', 'technique' => 'Crisp screenprint.',
            'recurringElement' => 'none', 'volumeMark' => 'none',
            'covers' => [
                ['bookId' => $first, 'titleText' => 'O Mapa', 'subtitleText' => '', 'authorText' => 'Ada Lovelace', 'volumeText' => '',
                    'palette' => 'Navy #102030, cream #f5efe6.', 'composition' => 'Top type.', 'motif' => 'Chart.', 'scene' => 'A map in waves.'],
                ['bookId' => $second, 'titleText' => 'O Mar', 'subtitleText' => '', 'authorText' => 'Ada Lovelace', 'volumeText' => '',
                    'palette' => 'Vermilion #c83e2b, ink #111318.', 'composition' => 'Split horizon.', 'motif' => 'Beacon.', 'scene' => 'A bright cliff.'],
            ],
        ];
        array_push(
            $this->answers,
            ['status' => 200, 'body' => self::answer(['brief' => 'Book one brief.', 'summary' => 'Um.'])],
            ['status' => 200, 'body' => self::answer(['brief' => 'Book two brief.', 'summary' => 'Dois.'])],
            ['status' => 200, 'body' => self::answer(['themes' => [['name' => 'Serigrafia Náutica', 'idea' => 'Crisp screenprint.']]])],
            ['status' => 200, 'body' => self::answer($plan)],
            $image([20, 40, 60]),
            $ok,
            $image([180, 50, 40]),
            $ok,
        );
        $seriesConv = self::body($call('POST', 'ai/conversations/act', [
            'kind' => 'series-covers', 'bookIds' => [$first, $second], 'action' => 'generate',
            'books' => $books, 'titles' => ['O Mapa', 'O Mar'], 'sets' => 1, 'tags' => ['editorial', 'screenprint'], 'uiLanguage' => 'pt-BR',
        ]))['conversation'];
        $this->assertSame([], $this->answers);
        $this->answers[] = ['status' => 200, 'body' => self::answer([
            'reply' => 'Salvei o visual do conjunto 1 como Coleção Serigráfica.',
            'redraw' => [],
            'preset' => [
                'name' => 'Coleção Serigráfica',
                'tags' => ['editorial', 'screenprint'],
                'notes' => 'Serigrafia nítida com serifa de alto contraste e cores intensas em bloco.',
            ],
        ])];
        $seriesView = self::body($call('POST', 'ai/conversations/act', [
            'id' => $seriesConv['id'], 'action' => 'ask', 'text' => 'Salva esse visual do conjunto 1 nos meus estilos.',
        ]))['conversation']['view'];
        $seriesReply = end($seriesView['chat']['log']);
        $this->assertSame('Coleção Serigráfica', $seriesReply['preset']['name'] ?? null);
        $allNames = array_column(self::body($call('GET', 'ai/cover-presets'))['presets']['items'], 'name');
        $this->assertSame(['Coleção Serigráfica', 'Editorial Neon Noturno'], $allNames);
    }


    /** @return array{0: App, 1: array<string, string>, 2: array<string, string>, 3: \Closure} */
    private function withKey(): array
    {
        [$app, $cookies, $csrf] = $this->installed();
        $call = fn (string $method, string $route, ?array $body = null) => $this->request($app, $method, $route, $body, $cookies, $method === 'POST' ? $csrf : []);
        $this->assertSame(200, $call('POST', 'ai/key', ['apiKey' => 'sk-test-0123456789'])->status);
        return [$app, $cookies, $csrf, $call];
    }

    /** @return array{0: App, 1: array<string, string>, 2: array<string, string>} */
    private function installed(): array
    {
        $this->root = $this->temporarySite();
        @mkdir($this->root . '/assets');
        symlink(dirname(__DIR__) . '/assets/i18n', $this->root . '/assets/i18n');
        $app = new App($this->root, fn (): int => $this->now);
        $this->listed = [['id' => 'gpt-5.5', 'created' => 1], ['id' => 'gpt-6', 'created' => 3], ['id' => 'gpt-6-mini', 'created' => 4],
            ['id' => 'gpt-image-1.5', 'created' => 1], ['id' => 'gpt-image-2.6', 'created' => 2], ['id' => 'tts-1', 'created' => 5]];
        $app->openAiPost = function (string $url, string $apiKey, string|array|null $body, int $maxBytes): array {
            if ($body === null && str_starts_with($url, Claude::MODELS)) {
                // Anthropic's Models API, for the Claude models.
                return is_int($this->claudeListed)
                    ? ['status' => $this->claudeListed, 'body' => '{"type":"error","error":{"type":"permission_error","message":"Not allowed."}}']
                    : ['status' => 200, 'body' => json_encode(['data' => $this->claudeListed, 'has_more' => false])];
            }
            if ($body === null && str_starts_with($url, 'https://generativelanguage.googleapis.com/')) {
                // Google's Models API, for the Gemini models.
                return ['status' => 200, 'body' => json_encode(['models' => $this->geminiListed])];
            }
            if ($body === null) {
                // The Models API, asked apart from the requests a test prepares answers for.
                $this->listings++;
                return is_int($this->listed)
                    ? ['status' => $this->listed, 'body' => '{"error":{"message":"Missing scope: api.model.read"}}']
                    : ['status' => 200, 'body' => json_encode(['object' => 'list', 'data' => $this->listed])];
            }
            // An image edit is a multipart form: its fields, with each file's bytes.
            $fields = is_array($body)
                ? array_map(static fn (mixed $value): mixed => $value instanceof \CURLStringFile
                    ? ['file' => $value->postname, 'type' => $value->mime, 'bytes' => $value->data] : $value, $body)
                : json_decode($body, true);
            $this->sent[] = ['url' => $url, 'apiKey' => $apiKey, 'body' => $fields];
            // Like OpenAI, a JSON body refuses a number sent as a string (a multipart form has only strings).
            foreach (['n', 'output_compression', 'partial_images'] as $number) {
                if (!is_array($body) && isset($fields[$number]) && !is_int($fields[$number])) {
                    return ['status' => 400, 'body' => json_encode(['error' => ['message' => "Invalid type for '$number': expected an integer, but got a string instead.",
                        'type' => 'invalid_request_error', 'param' => $number, 'code' => 'invalid_type']])];
                }
            }
            // An answer may be a function, for what happens on the server while the AI answers.
            $answer = array_shift($this->answers);
            return $answer instanceof \Closure ? $answer() : ($answer ?? ['status' => 500, 'body' => '{"error":{"message":"No answer prepared"}}']);
        };
        $app->aiImageFetch = static fn (string $url): ?string => null;
        $response = $this->request($app, 'POST', 'install/finish', [
            'password' => 'correct horse battery', 'passwordConfirm' => 'correct horse battery', 'dataDir' => '', 'language' => 'en', 'theme' => 'system',
        ]);
        $this->assertSame(200, $response->status, $response->body);
        return [$app, [Sessions::COOKIE => (string) self::cookieValue($response, Sessions::COOKIE)], ['X-Foliore-CSRF' => self::body($response)['csrf']]];
    }

    /** Another browser's session of the same account. @return array{0: null, 1: array<string, string>, 2: array<string, string>} */
    private function signIn(App $app): array
    {
        $response = $this->request($app, 'POST', 'auth/login', ['username' => 'admin', 'password' => 'correct horse battery']);
        $this->assertSame(200, $response->status, $response->body);
        return [null, [Sessions::COOKIE => (string) self::cookieValue($response, Sessions::COOKIE)], ['X-Foliore-CSRF' => self::body($response)['csrf']]];
    }

    private function upload(App $app, array $cookies, array $csrf, string $path): string
    {
        $bytes = (string) file_get_contents($path);
        $start = $this->request($app, 'POST', 'uploads/start', ['name' => 'book.epub', 'size' => strlen($bytes)], $cookies, $csrf);
        $id = self::body($start)['id'];
        $part = $this->rawRequest($app, 'POST', ['api' => 'uploads/part', 'id' => $id, 'offset' => '0'], $bytes, $cookies, $csrf);
        $this->assertSame(200, $part->status, $part->body);
        $finish = $this->request($app, 'POST', 'uploads/finish', ['id' => $id], $cookies, $csrf);
        $this->assertSame(200, $finish->status, $finish->body);
        return self::body($finish)['result']['bookId'];
    }
}

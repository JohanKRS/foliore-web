<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Ai\AiFailure;
use Foliore\Ai\AiService;
use Foliore\Ai\BookChat;
use Foliore\Ai\CoverDesign;
use Foliore\Ai\Gemini;
use Foliore\Ai\GeminiModels;

/**
 * Gemini with a Google API key, against a fake Interactions API: a request
 * written for OpenAI's Responses API goes as an interaction (instructions,
 * images, the answer's schema, Google Search, the thinking level), the
 * answer comes back as the text AiService reads with Google's search
 * suggestions kept apart, the reader's tools and Gemini's thinking go back
 * and forth, a setting the model refuses is taken out, the newest model
 * steps down when the key's plan can't use it, covers are drawn at the size
 * asked for, the key's models give "the newest", and a voice conversation
 * gets a token that holds its setup.
 */
final class GeminiTest extends TestCase
{
    /** @var list<array{url: string, apiKey: string, body: ?array}> */
    private array $sent = [];
    /** @var list<array{status: int, body: string}> */
    private array $answers = [];

    public function testAResponsesRequestGoesAsAnInteraction(): void
    {
        $suggestions = '<style>.chip{color:#1f1f1f}</style><div class="container"><a class="chip" href="https://www.google.com/search?q=Dom+Casmurro">Dom Casmurro</a></div>';
        $this->answers[] = self::interaction([
            ['type' => 'thought', 'signature' => 'sig-1'],
            ['type' => 'model_output', 'content' => [['type' => 'text', 'text' => 'Let me check the publisher.']]],
            ['type' => 'google_search_call', 'id' => 'g1', 'arguments' => ['queries' => ['Dom Casmurro 1899']]],
            ['type' => 'google_search_result', 'call_id' => 'g1', 'result' => [['search_suggestions' => $suggestions]]],
            ['type' => 'model_output', 'content' => [['type' => 'text', 'text' => '{"title":"Dom Casmurro",'], ['type' => 'text', 'text' => '"year":1899}']]],
        ]);
        $preview = 'data:image/jpeg;base64,' . base64_encode(self::jpeg(1200, 1800, [20, 40, 60]));
        $gemini = $this->gemini('gemini-4-carbon', 'high');
        $answer = $gemini->response([
            'model' => 'gpt-6',
            'instructions' => "You fill in a book's details.\n",
            'input' => [['role' => 'user', 'content' => [
                ['type' => 'input_text', 'text' => 'Fill in the details.'],
                ['type' => 'input_image', 'image_url' => $preview, 'detail' => 'low'],
            ]]],
            'tools' => [['type' => 'web_search']],
            'tool_choice' => 'auto',
            'reasoning' => ['effort' => 'low'],
            'prompt_cache_key' => 'foliore_metadata',
            'text' => ['format' => ['type' => 'json_schema', 'name' => 'foliore_metadata', 'strict' => true,
                'schema' => ['type' => 'object', 'properties' => ['title' => ['type' => 'string']], 'required' => ['title'], 'additionalProperties' => false]]],
        ]);
        // The text after the last search, its pieces joined: what AiService reads.
        $this->assertSame('{"title":"Dom Casmurro","year":1899}', $answer['output_text']);
        $this->assertSame('gemini-4-carbon', $answer['model']);
        // Google's suggestions are kept apart, to show with the answer, once.
        $this->assertSame([$suggestions], $gemini->suggestions());
        $this->assertSame([], $gemini->suggestions());

        $this->assertSame(1, count($this->sent));
        ['url' => $url, 'apiKey' => $apiKey, 'body' => $body] = $this->sent[0];
        $this->assertSame([Gemini::INTERACTIONS, 'AIza-test'], [$url, $apiKey]);
        $this->assertSame('gemini-4-carbon', $body['model']);
        $this->assertSame("You fill in a book's details.", $body['system_instruction']);
        $this->assertSame(1, count($body['input']));
        $this->assertSame('user_input', $body['input'][0]['type']);
        $this->assertSame(['type' => 'text', 'text' => 'Fill in the details.'], $body['input'][0]['content'][0]);
        $image = $body['input'][0]['content'][1];
        $this->assertSame(['image', 'image/jpeg', 'low'], [$image['type'], $image['mime_type'], $image['resolution']]);
        $this->assertSame([1200, 1800], array_slice(getimagesizefromstring((string) base64_decode($image['data'], true)), 0, 2));
        // The web is Google Search, and reading a page found.
        $this->assertSame([['type' => 'google_search'], ['type' => 'url_context']], $body['tools']);
        $this->assertSame(['type' => 'text', 'mime_type' => 'application/json', 'schema' => ['type' => 'object', 'properties' => ['title' => ['type' => 'string']],
            'required' => ['title'], 'additionalProperties' => false]], $body['response_format']);
        // The effort is the client's thinking level; nothing is kept at Google.
        $this->assertSame(['thinking_level' => 'high'], $body['generation_config']);
        $this->assertFalse($body['store']);
        // Nothing of OpenAI's own goes along.
        $this->assertSame([], array_intersect(array_keys($body), ['instructions', 'reasoning', 'text', 'tool_choice', 'prompt_cache_key']));
    }

    public function testTheReadersToolsAndGeminisThinkingGoBackAndForth(): void
    {
        $this->answers[] = self::interaction([
            ['type' => 'thought', 'signature' => 'sig-2'],
            ['type' => 'function_call', 'id' => 'call-1', 'name' => 'search_book', 'arguments' => ['query' => 'Capitu']],
        ]);
        $answer = $this->gemini()->response([
            'instructions' => 'Talk about the book.',
            'input' => [
                ['role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Hello.']]],
                ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'Who is Capitu?']]],
                ['role' => 'user', 'content' => 'And Bentinho?'],
            ],
            'tools' => [['type' => 'function', 'name' => 'search_book', 'description' => 'Search.', 'parameters' => ['type' => 'object', 'properties' => []]]],
        ]);
        $body = $this->sent[0]['body'];
        // It starts with the person, one side at a time.
        $this->assertSame(['user_input', 'model_output', 'user_input'], array_column($body['input'], 'type'));
        $this->assertSame('Begin.', $body['input'][0]['content'][0]['text']);
        $this->assertSame(['Who is Capitu?', 'And Bentinho?'], array_column($body['input'][2]['content'], 'text'));
        $this->assertSame([['type' => 'function', 'name' => 'search_book', 'description' => 'Search.', 'parameters' => ['type' => 'object', 'properties' => []]]],
            $body['tools']);
        // No text, but a call of a tool: the thinking and the call come back as the Responses API's items.
        $this->assertSame(null, $answer['output_text']);
        $this->assertSame(['reasoning', 'function_call'], array_column($answer['output'], 'type'));
        $this->assertTrue(str_starts_with($answer['output'][0]['encrypted_content'], Gemini::THOUGHT));
        $this->assertSame(['call-1', 'search_book', '{"query":"Capitu"}'],
            [$answer['output'][1]['call_id'], $answer['output'][1]['name'], $answer['output'][1]['arguments']]);

        // They go back as they came, with the tool's answer; another provider's thinking is left out.
        $this->sent = [];
        $this->answers[] = self::interaction([['type' => 'model_output', 'content' => [['type' => 'text', 'text' => 'Capitu is Bentinho\'s love.']]]]);
        $this->gemini()->response([
            'input' => [
                ['role' => 'user', 'content' => 'Who is Capitu?'],
                ['type' => 'reasoning', 'encrypted_content' => 'gAAAA-openai'],
                ...$answer['output'],
                ['type' => 'function_call_output', 'call_id' => 'call-1', 'output' => '{"matches":[]}'],
            ],
            'tool_choice' => 'none',
            'tools' => [['type' => 'function', 'name' => 'search_book', 'description' => 'Search.', 'parameters' => ['type' => 'object']]],
        ]);
        $body = $this->sent[0]['body'];
        $this->assertSame(['user_input', 'thought', 'function_call', 'function_result'], array_column($body['input'], 'type'));
        $this->assertSame('sig-2', $body['input'][1]['signature']);
        $this->assertSame(['call-1', 'search_book', ['query' => 'Capitu']], [$body['input'][2]['id'], $body['input'][2]['name'], $body['input'][2]['arguments']]);
        $this->assertSame(['call-1', '{"matches":[]}'], [$body['input'][3]['call_id'], $body['input'][3]['result']]);
        // Enough looking: it answers with what it has.
        $this->assertSame('none', $body['generation_config']['tool_choice']);

        // An answer with neither text nor a call is a failure.
        $this->answers[] = self::interaction([['type' => 'thought', 'signature' => 's']]);
        $failure = $this->assertThrows(AiFailure::class, fn () => $this->gemini()->response(['input' => 'Fill.']));
        $this->assertSame('request_failed', $failure->reason);
    }

    public function testASettingTheModelRefusesIsTakenOut(): void
    {
        $schema = ['type' => 'object', 'properties' => ['title' => ['type' => 'string']]];
        $this->answers[] = self::error(400, 'invalid_request', 'Tool url_context is not supported for this model.');
        $this->answers[] = self::error(400, 'invalid_request', 'response_format with a schema is not supported together with google_search.');
        $this->answers[] = self::error(400, 'invalid_request', 'thinking_level is not supported for this model.');
        $this->answers[] = self::interaction([['type' => 'model_output', 'content' => [['type' => 'text', 'text' => '{"title":"A"}']]]]);
        $gemini = $this->gemini();
        $answer = $gemini->response(['instructions' => 'Fill.', 'input' => 'Book.', 'tools' => [['type' => 'web_search']],
            'text' => ['format' => ['type' => 'json_schema', 'schema' => $schema]]]);
        $this->assertSame('{"title":"A"}', $answer['output_text']);
        $this->assertSame(4, count($this->sent));
        $last = $this->sent[3]['body'];
        $this->assertSame([['type' => 'google_search']], $last['tools']);
        $this->assertFalse(isset($last['response_format']));
        $this->assertFalse(isset($last['generation_config']));
        // The answer's form goes in the instructions instead.
        $this->assertTrue(str_contains($last['system_instruction'], '{"type":"object","properties":{"title":{"type":"string"}}}'));

        // The same client leaves them out from the start.
        $this->sent = [];
        $this->answers[] = self::interaction([['type' => 'model_output', 'content' => [['type' => 'text', 'text' => 'ok']]]]);
        $gemini->response(['input' => 'Again.', 'tools' => [['type' => 'web_search']]]);
        $this->assertSame([['type' => 'google_search']], $this->sent[0]['body']['tools']);
        $this->assertFalse(isset($this->sent[0]['body']['generation_config']));

        // Another refusal is not one to work around; an answer cut short is a failure.
        $this->sent = [];
        $this->answers[] = self::error(400, 'invalid_request', 'input: content must not be empty');
        $failure = $this->assertThrows(AiFailure::class, fn () => $this->gemini()->response(['input' => 'Fill.']));
        $this->assertSame('input: content must not be empty', $failure->detail);
        $this->assertSame(1, count($this->sent));
        $this->answers[] = ['status' => 200, 'body' => (string) json_encode(['status' => 'incomplete', 'steps' => []])];
        $failure = $this->assertThrows(AiFailure::class, fn () => $this->gemini()->response(['input' => 'Fill.']));
        $this->assertTrue(str_contains((string) $failure->detail, 'cut off'));
        // Tools only OpenAI runs are never sent.
        $this->assertThrows(\LogicException::class, fn () => $this->gemini()->response(['input' => 'Draw.', 'tools' => [['type' => 'image_generation']]]));
    }

    public function testTheNewestStepsDownWhenTheKeysPlanCantUseIt(): void
    {
        $this->answers[] = self::error(429, 'quota_exceeded', 'Quota exceeded for metric: generate_content_free_tier_requests, limit: 0, model: gemini-4-carbon');
        $this->answers[] = self::error(403, 'permission_denied', 'gemini-4-neon is only available on paid plans.');
        $this->answers[] = self::interaction([['type' => 'model_output', 'content' => [['type' => 'text', 'text' => 'ok']]]]);
        $answer = $this->gemini('gemini-4-carbon', 'medium', ['gemini-4-neon', 'gemini-4-hydrogen'])->response(['input' => 'Fill.']);
        $this->assertSame('ok', $answer['output_text']);
        $this->assertSame(['gemini-4-carbon', 'gemini-4-neon', 'gemini-4-hydrogen'], array_map(static fn (array $sent): string => $sent['body']['model'], $this->sent));

        // A model chosen is never changed: its failure is the person's to see.
        $this->sent = [];
        $this->answers[] = self::error(429, 'quota_exceeded', 'Quota exceeded for metric: generate_content_free_tier_requests, limit: 0');
        $failure = $this->assertThrows(AiFailure::class, fn () => $this->gemini('gemini-4-carbon')->response(['input' => 'Fill.']));
        $this->assertSame('gemini_quota', $failure->reason);
        $this->assertSame(1, count($this->sent));
    }

    public function testGooglesErrorsAreExplained(): void
    {
        $cases = [
            [400, '{"error":{"code":400,"message":"API key not valid. Please pass a valid API key.","status":"INVALID_ARGUMENT","details":[{"reason":"API_KEY_INVALID"}]}}',
                'gemini_key_rejected', 'API key not valid. Please pass a valid API key.'],
            [401, '{"error":{"code":"authentication","message":"Missing key."}}', 'gemini_key_rejected', 'Missing key.'],
            [403, '{"error":{"code":"permission_denied","message":"The project has no access."}}', 'gemini_key_rejected', 'The project has no access.'],
            [402, '{"error":{"code":"payment_required","message":"Prepay credits are used up."}}', 'gemini_quota', 'Prepay credits are used up.'],
            [429, '{"error":{"code":"quota_exceeded","message":"Quota exceeded."}}', 'gemini_quota', 'Quota exceeded.'],
            [429, '{"error":{"code":"rate_limit_exceeded","message":"Slow down."}}', 'rate_limited', 'Slow down.'],
            [503, '{"error":{"code":"service_unavailable","message":"The model is overloaded."}}', 'rate_limited', 'The model is overloaded.'],
            [404, '{"error":{"code":"not_found","message":"models/gemini-9 is not found."}}', 'request_failed', 'models/gemini-9 is not found.'],
        ];
        foreach ($cases as [$status, $body, $reason, $detail]) {
            $failure = AiFailure::fromGemini($status, $body);
            $this->assertSame([$reason, $detail], [$failure->reason, $failure->detail], $body);
        }
        $this->assertSame(['request_failed', 'Google answered HTTP 502'], [AiFailure::fromGemini(502, '<html>Bad gateway</html>')->reason,
            AiFailure::fromGemini(502, '<html>Bad gateway</html>')->detail]);
    }

    public function testGeminiGetsTheSameLetteringBriefWithoutExampleImages(): void
    {
        $gemini = $this->gemini('gemini-4-carbon', 'medium', [], 'high');
        $service = new AiService(null, $gemini, $gemini);
        $draft = ['name' => 'Sinal', 'tags' => ['monoline', 'orbit'], 'notes' => 'Letras orbitais.'];
        $this->answers[] = self::interaction([['type' => 'model_output', 'content' => [['type' => 'text', 'text' => json_encode($draft)]]]]);
        $this->assertSame($draft, $service->designCoverPreset('space', 'pt-BR'));
        $this->assertFalse(isset($this->sent[0]['body']['tools']));

        $this->answers[] = self::drawn(self::jpeg(832, 1248, [120, 30, 30]));
        $service->generateCover(['title' => 'Órbita', 'subtitle' => 'Céu e chão', 'authors' => ['José Luz']], '', '', null,
            tags: CoverDesign::tags($draft['tags']), ratio: '5:8', themeLines: CoverDesign::themeLines(['idea' => 'An eclipse.', 'interaction' => 'The Ó holds the sun.']));
        $request = $this->sent[1]['body'];
        $this->assertSame(['text'], array_column($request['input'], 'type'));
        $this->assertSame('2:3', $request['response_format']['aspect_ratio']);
        $prompt = $request['input'][0]['text'];
        foreach (['Title: "Órbita"', 'Subtitle: "Céu e chão"', 'Author(s): "José Luz"', 'The Ó holds the sun.', '2:3 vertical ratio'] as $line) {
            $this->assertTrue(str_contains($prompt, $line), $line);
        }
    }

    public function testCoversAreDrawnAtTheSizeAskedFor(): void
    {
        // A cover in 2:3 comes back at the size asked for, drawn at the resolution about as large.
        $this->answers[] = self::drawn(self::jpeg(832, 1248, [120, 30, 30]));
        $gemini = $this->gemini('gemini-4-carbon', 'medium', [], 'high');
        $jpeg = $gemini->image('A gothic cover.', ['size' => '1024x1536', 'quality' => 'high', 'output_format' => 'jpeg']);
        $this->assertSame([1024, 1536], array_slice(getimagesizefromstring($jpeg), 0, 2));
        $body = $this->sent[0]['body'];
        $this->assertSame([Gemini::INTERACTIONS, 'gemini-nano-banana-3'], [$this->sent[0]['url'], $body['model']]);
        $this->assertSame([['type' => 'text', 'text' => 'A gothic cover.']], $body['input']);
        $this->assertSame(['type' => 'image', 'mime_type' => 'image/jpeg', 'aspect_ratio' => '2:3', 'image_size' => '2K'], $body['response_format']);
        $this->assertSame(['thinking_level' => 'high'], $body['generation_config']);
        $this->assertSame(['prompt' => 'A gothic cover.', 'images' => 0], $gemini->lastImage);

        // 5:8, which Gemini doesn't draw, is drawn in 2:3 and its middle kept.
        $this->assertSame(['2:3', '2K'], Gemini::drawnAs(1000, 1600));
        $this->assertSame(['1:1', '1K'], Gemini::drawnAs(1024, 1024));
        $this->assertSame(['3:4', '4K'], Gemini::drawnAs(2448, 3264));
        $this->assertFalse(Gemini::drawsRatio('5:8'));
        $this->sent = [];
        $this->answers[] = self::drawn(self::jpeg(832, 1248, [30, 30, 120]));
        $jpeg = $gemini->editImages('Redraw it.', [self::jpeg(400, 640, [1, 2, 3]), self::jpeg(300, 300, [4, 5, 6])], ['size' => '1000x1600', 'quality' => 'auto']);
        $this->assertSame([1000, 1600], array_slice(getimagesizefromstring($jpeg), 0, 2));
        $body = $this->sent[0]['body'];
        $this->assertSame(['text', 'image', 'image'], array_column($body['input'], 'type'));
        $this->assertSame('2:3', $body['response_format']['aspect_ratio']);
        $this->assertFalse(isset($body['generation_config']));

        // A setting the image model refuses goes; a refusal to draw says what Gemini said.
        $this->sent = [];
        $this->answers[] = self::error(400, 'invalid_request', 'image_size is not supported by this model.');
        $this->answers[] = self::drawn(self::jpeg(768, 1152, [0, 0, 0]));
        $gemini->image('Again.', ['size' => '1024x1536', 'quality' => 'medium']);
        $this->assertFalse(isset($this->sent[1]['body']['response_format']['image_size']));
        $this->assertSame(['thinking_level' => 'medium'], $this->sent[1]['body']['generation_config']);
        $this->answers[] = self::interaction([['type' => 'model_output', 'content' => [['type' => 'text', 'text' => 'I can\'t draw that.']]]]);
        $failure = $this->assertThrows(AiFailure::class, fn () => $gemini->image('Something.', ['size' => '1024x1536']));
        $this->assertSame('Gemini drew no image: I can\'t draw that.', $failure->detail);
    }

    public function testTheKeysModelsGiveTheNewest(): void
    {
        $model = static fn (string $id, array $methods = ['generateContent'], ?bool $thinking = null): array
            => ['name' => 'models/' . $id, 'supportedGenerationMethods' => $methods] + ($thinking === null ? [] : ['thinking' => $thinking]);
        $this->answers[] = ['status' => 200, 'body' => (string) json_encode(['models' => [
            $model('gemini-4-hydrogen', thinking: true), $model('gemini-4-carbon', thinking: true), $model('gemini-4-neon', thinking: true),
            $model('gemini-4-carbon-preview', thinking: true), $model('gemini-3.1-pro'), $model('gemini-2.5-flash'),
        ], 'nextPageToken' => 'p2'])];
        $this->answers[] = ['status' => 200, 'body' => (string) json_encode(['models' => [
            $model('gemini-nano-banana-3'), $model('gemini-nano-banana-2.1'), $model('gemini-3.1-flash-image'), $model('gemini-4-hydrogen-tts'),
            $model('gemini-embedding-2', ['embedContent']), $model('gemini-4-argon', thinking: true), $model('gemini-4-hydrogen-001'),
        ]])];
        $this->answers[] = ['status' => 200, 'body' => (string) json_encode(['models' => [
            $model('gemini-4-hydrogen'), $model('gemini-4-live', ['bidiGenerateContent']), $model('gemini-3.8-live', ['bidiGenerateContent']),
            $model('gemini-4-live-translate', ['bidiGenerateContent']), $model('gemini-4-live-extended-thinking', ['bidiGenerateContent']),
        ]])];
        $models = $this->gemini()->models();
        $this->assertSame([Gemini::MODELS . '?pageSize=1000', Gemini::MODELS . '?pageSize=1000&pageToken=p2', Gemini::BETA_MODELS . '?pageSize=1000'],
            array_column($this->sent, 'url'));
        $this->assertSame([null, null, null], array_column($this->sent, 'body'));

        $choices = GeminiModels::choices($models);
        // Newest version first, the most capable first; previews after; the image, voice, speech and dated models apart.
        $this->assertSame(['gemini-4-carbon', 'gemini-4-carbon-preview', 'gemini-4-neon', 'gemini-4-hydrogen', 'gemini-4-argon', 'gemini-3.1-pro'],
            array_column($choices['text'], 'id'));
        $this->assertSame(['gemini-nano-banana-3', 'gemini-nano-banana-2.1', 'gemini-3.1-flash-image'], array_column($choices['image'], 'id'));
        $this->assertSame(['gemini-4-live', 'gemini-3.8-live'], array_column($choices['voice'], 'id'));
        $this->assertSame([true, true, true, true, true, true], array_column($choices['text'], 'reasoning'));
        $this->assertSame('gemini-4-carbon', GeminiModels::newest($choices['text']));
        $this->assertSame(['gemini-4-neon', 'gemini-4-hydrogen'], GeminiModels::stepDown($choices['text'], 'gemini-4-carbon'));
        $this->assertSame([], GeminiModels::stepDown($choices['text'], 'gemini-3.1-pro'));
        $this->assertSame('gemini-nano-banana-3', GeminiModels::newestImage($choices['image']));
        $this->assertSame('gemini-4-live', GeminiModels::newestVoice($choices['voice']));
        $this->assertTrue(GeminiModels::waitsForTools('gemini-4-live'));
        $this->assertFalse(GeminiModels::waitsForTools('gemini-3.5-live'));
        $this->assertSame(null, GeminiModels::newest([]));
        // A key that lists only the older models writes with them.
        $this->assertSame(['gemini-2.5-flash'], array_column(GeminiModels::choices([['id' => 'gemini-2.5-flash', 'methods' => ['generateContent'], 'thinking' => null]])['text'], 'id'));
    }

    public function testAVoiceConversationGetsATokenThatHoldsItsSetup(): void
    {
        $setup = BookChat::liveSetup(['title' => 'Dom Casmurro', 'authors' => ['Machado de Assis'], 'language' => 'pt-BR', 'series' => null], 5,
            'gemini-4-live', 'Kore', 'Brazilian Portuguese', 'pt-BR', ['section' => 2, 'title' => 'XXV', 'percent' => 16, 'readTo' => 3], false,
            'Olhos de ressaca', [['who' => 'me', 'text' => 'Quem é José Dias?']]);
        $this->assertSame('models/gemini-4-live', $setup['model']);
        $this->assertSame(['responseModalities' => ['AUDIO'], 'speechConfig' => ['voiceConfig' => ['prebuiltVoiceConfig' => ['voiceName' => 'Kore']], 'languageCode' => 'pt-BR']],
            $setup['generationConfig']);
        $instructions = $setup['systemInstruction']['parts'][0]['text'];
        foreach (['Speak Brazilian Portuguese', 'The reader is in section 2, "XXV", 16% into the book.', 'They have read up to section 3',
            'They selected this passage to ask about: "Olhos de ressaca"', 'Reader: Quem é José Dias?'] as $part) {
            $this->assertTrue(str_contains($instructions, $part), $part);
        }
        $tools = $setup['tools'][0]['functionDeclarations'];
        $this->assertSame(['search_book', 'read_section', 'table_of_contents'], array_column($tools, 'name'));
        // The model waits for what the book says before it goes on.
        $this->assertSame(['BLOCKING'], array_values(array_unique(array_column($tools, 'behavior'))));
        $this->assertSame(['query'], $tools[0]['parametersJsonSchema']['required']);
        $this->assertTrue(isset($setup['inputAudioTranscription'], $setup['outputAudioTranscription'], $setup['contextWindowCompression']['slidingWindow']));
        // An older Live model is not asked to wait.
        $older = BookChat::liveSetup(['title' => 'A', 'authors' => [], 'language' => null, 'series' => null], 1, 'gemini-3.5-live', 'Puck', 'English', null,
            ['section' => 1, 'title' => '', 'percent' => 0, 'readTo' => 1], true, null, []);
        $this->assertFalse(isset($older['tools'][0]['functionDeclarations'][0]['behavior']));
        $this->assertFalse(isset($older['generationConfig']['speechConfig']['languageCode']));

        $this->answers[] = ['status' => 200, 'body' => '{"name":"auth_tokens/abc123","uses":1}'];
        $this->assertSame('auth_tokens/abc123', $this->gemini()->liveToken($setup));
        ['url' => $url, 'apiKey' => $apiKey, 'body' => $body] = $this->sent[0];
        $this->assertSame([Gemini::AUTH_TOKENS, 'AIza-test', 1], [$url, $apiKey, $body['uses']]);
        $this->assertSame(json_decode((string) json_encode($setup), true), $body['bidiGenerateContentSetup']);
        $this->answers[] = ['status' => 200, 'body' => '{}'];
        $this->assertThrows(AiFailure::class, fn () => $this->gemini()->liveToken($setup));
    }

    /** @param list<string> $stepDown */
    private function gemini(string $model = 'gemini-4-hydrogen', ?string $effort = 'medium', array $stepDown = [], string $quality = 'auto'): Gemini
    {
        return new Gemini('AIza-test', function (string $url, string $apiKey, string|array|null $body, int $maxBytes): array {
            $this->sent[] = ['url' => $url, 'apiKey' => $apiKey, 'body' => is_string($body) ? json_decode($body, true) : null];
            return array_shift($this->answers) ?? ['status' => 500, 'body' => '{"error":{"code":"internal","message":"No answer prepared"}}'];
        }, $model, $effort, 'gemini-nano-banana-3', $quality, $stepDown);
    }

    private static function interaction(array $steps, string $status = 'completed'): array
    {
        return ['status' => 200, 'body' => (string) json_encode(['id' => 'int_1', 'status' => $status, 'model' => null, 'steps' => $steps,
            'usage' => ['total_input_tokens' => 10, 'total_output_tokens' => 5]])];
    }

    private static function drawn(string $jpeg): array
    {
        return self::interaction([['type' => 'model_output', 'content' => [['type' => 'image', 'mime_type' => 'image/jpeg', 'data' => base64_encode($jpeg)]]]]);
    }

    private static function error(int $status, string $code, string $message): array
    {
        return ['status' => $status, 'body' => (string) json_encode(['error' => ['code' => $code, 'message' => $message]])];
    }
}

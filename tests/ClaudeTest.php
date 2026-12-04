<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Ai\AiFailure;
use Foliore\Ai\Claude;
use Foliore\Ai\ClaudeModels;

/**
 * Claude with an Anthropic API key, against a fake Messages API: a request
 * written for OpenAI's Responses API goes as a Messages one (instructions,
 * images, the answer's schema, the web, the effort), the answer comes back
 * as the text AiService reads, a paused search goes on, a setting the model
 * refuses is taken out, and the key's models give "the newest".
 */
final class ClaudeTest extends TestCase
{
    /** @var list<array{url: string, apiKey: string, body: ?array}> */
    private array $sent = [];
    /** @var list<array{status: int, body: string}> */
    private array $answers = [];

    public function testAResponsesRequestGoesAsAMessagesOne(): void
    {
        $this->answers[] = self::message([
            ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig'],
            ['type' => 'text', 'text' => 'Let me check the publisher.'],
            ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'Dom Casmurro 1899']],
            ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []],
            ['type' => 'text', 'text' => '{"title":"Dom Casmurro",'],
            ['type' => 'text', 'text' => '"year":1899}', 'citations' => [['type' => 'web_search_result_location', 'url' => 'https://example.org']]],
        ]);
        $preview = 'data:image/jpeg;base64,' . base64_encode(self::jpeg(1200, 1800, [20, 40, 60]));
        $answer = $this->claude('claude-opus-5-5', 'high')->response([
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
        $this->assertSame('claude-opus-5-5', $answer['model']);

        $this->assertSame(1, count($this->sent));
        ['url' => $url, 'apiKey' => $apiKey, 'body' => $body] = $this->sent[0];
        $this->assertSame('https://api.anthropic.com/v1/messages', $url);
        $this->assertSame('sk-ant-test', $apiKey);
        $this->assertSame('claude-opus-5-5', $body['model']);
        $this->assertTrue($body['max_tokens'] >= 8000);
        // The instructions are the system prompt, read from the cache on the next request of a kind.
        $this->assertSame([['type' => 'text', 'text' => "You fill in a book's details.", 'cache_control' => ['type' => 'ephemeral']]], $body['system']);
        $this->assertSame(1, count($body['messages']));
        $this->assertSame('user', $body['messages'][0]['role']);
        $this->assertSame(['type' => 'text', 'text' => 'Fill in the details.'], $body['messages'][0]['content'][0]);
        // A low-detail preview goes small, as a JPEG.
        $image = $body['messages'][0]['content'][1];
        $this->assertSame(['type' => 'base64', 'media_type' => 'image/jpeg'], array_intersect_key($image['source'], ['type' => 1, 'media_type' => 1]));
        $size = getimagesizefromstring((string) base64_decode($image['source']['data'], true));
        $this->assertSame([256, 384], [$size[0], $size[1]]);
        // The web: search, and reading a page found.
        $this->assertSame(['web_search_20260209', 'web_fetch_20260209'], array_column($body['tools'], 'type'));
        $this->assertSame(['web_search', 'web_fetch'], array_column($body['tools'], 'name'));
        // The schema and the effort (the client's, not OpenAI's) in output_config, adaptive thinking, server-side fallbacks.
        $this->assertSame(['type' => 'json_schema', 'schema' => ['type' => 'object', 'properties' => ['title' => ['type' => 'string']], 'required' => ['title'],
            'additionalProperties' => false]], $body['output_config']['format']);
        $this->assertSame('high', $body['output_config']['effort']);
        $this->assertSame(['type' => 'adaptive'], $body['thinking']);
        $this->assertSame('default', $body['fallbacks']);
        // Nothing of OpenAI's own goes along.
        $this->assertSame([], array_intersect(array_keys($body), ['input', 'instructions', 'reasoning', 'text', 'tool_choice', 'prompt_cache_key']));
    }

    public function testAConversationGoesAsAlternatingTurns(): void
    {
        $this->answers[] = self::message([['type' => 'text', 'text' => 'Done.']]);
        $this->claude('claude-haiku-4-5', null, false)->response([
            'instructions' => 'Talk about covers.',
            'input' => [
                ['role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Here are four covers.']]],
                ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'Darker.']]],
                ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => '  ']]],
                ['role' => 'user', 'content' => 'And bigger letters.'],
                ['role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Like this?']]],
            ],
        ]);
        $body = $this->sent[0]['body'];
        // It starts and ends with the person, one side at a time, without empty text.
        $this->assertSame(['user', 'assistant', 'user', 'assistant', 'user'], array_column($body['messages'], 'role'));
        $this->assertSame('Begin.', $body['messages'][0]['content'][0]['text']);
        $this->assertSame(['Darker.', 'And bigger letters.'], array_column($body['messages'][2]['content'], 'text'));
        $this->assertSame('Go on.', $body['messages'][4]['content'][0]['text']);
        // What was said so far is read from the cache on the next message.
        $this->assertSame(['type' => 'ephemeral'], $body['messages'][4]['content'][0]['cache_control']);
        // A model without an effort or adaptive thinking gets neither.
        $this->assertFalse(isset($body['output_config']));
        $this->assertFalse(isset($body['thinking']));
        $this->assertFalse(isset($body['tools']));
    }

    public function testAPausedSearchGoesOn(): void
    {
        $searched = [
            ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'a']],
            ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []],
        ];
        $this->answers[] = self::message($searched, 'pause_turn');
        $this->answers[] = self::message([['type' => 'text', 'text' => '{"brief":"Gothic."}']]);
        $answer = $this->claude()->response(['input' => 'Research the book.', 'tools' => [['type' => 'web_search']]]);
        $this->assertSame('{"brief":"Gothic."}', $answer['output_text']);
        $this->assertSame(2, count($this->sent));
        // The paused turn goes back as it came, for Claude to go on from it.
        $again = $this->sent[1]['body']['messages'];
        $this->assertSame(['user', 'assistant'], array_column($again, 'role'));
        $this->assertSame($searched, $again[1]['content']);

        // A search that never finishes stops.
        $this->sent = [];
        for ($i = 0; $i < 6; $i++) {
            $this->answers[] = self::message($searched, 'pause_turn');
        }
        $failure = $this->assertThrows(AiFailure::class, fn () => $this->claude()->response(['input' => 'Research.', 'tools' => [['type' => 'web_search']]]));
        $this->assertSame('request_failed', $failure->reason);
        $this->assertSame(5, count($this->sent));
    }

    public function testARefusalOrACutAnswerIsAFailure(): void
    {
        $this->answers[] = self::message([], 'refusal', ['category' => 'cyber']);
        $failure = $this->assertThrows(AiFailure::class, fn () => $this->claude()->response(['input' => 'Fill.']));
        $this->assertSame('request_failed', $failure->reason);
        $this->assertTrue(str_contains((string) $failure->detail, 'declined'));
        $this->assertTrue(str_contains((string) $failure->detail, 'cyber'));

        $this->answers[] = self::message([['type' => 'text', 'text' => '{"title":']], 'max_tokens');
        $failure = $this->assertThrows(AiFailure::class, fn () => $this->claude()->response(['input' => 'Fill.']));
        $this->assertTrue(str_contains((string) $failure->detail, 'cut off'));
    }

    public function testASettingTheModelRefusesIsTakenOut(): void
    {
        $schema = ['type' => 'object', 'properties' => ['title' => ['type' => 'string']]];
        $this->answers[] = self::error(400, 'invalid_request_error', 'fallbacks: Extra inputs are not permitted');
        $this->answers[] = self::error(400, 'invalid_request_error', 'output_config.format: this model does not support structured outputs');
        $this->answers[] = self::error(400, 'invalid_request_error', 'output_config.effort: Extra inputs are not permitted');
        $this->answers[] = self::message([['type' => 'text', 'text' => '```json' . "\n" . '{"title":"A"}' . "\n```"]]);
        $claude = $this->claude();
        $answer = $claude->response(['instructions' => 'Fill.', 'input' => 'Book.', 'text' => ['format' => ['type' => 'json_schema', 'schema' => $schema]]]);
        $this->assertSame("```json\n{\"title\":\"A\"}\n```", $answer['output_text']);
        $this->assertSame(4, count($this->sent));
        $last = $this->sent[3]['body'];
        $this->assertFalse(isset($last['fallbacks']));
        $this->assertFalse(isset($last['output_config']));
        // The answer's form goes in the instructions instead.
        $this->assertSame(2, count($last['system']));
        $this->assertTrue(str_contains($last['system'][1]['text'], '{"type":"object","properties":{"title":{"type":"string"}}}'));
        $this->assertSame(['type' => 'adaptive'], $last['thinking']);

        // The next request of the same client leaves the fallbacks out from the start.
        $this->sent = [];
        $this->answers[] = self::message([['type' => 'text', 'text' => 'ok']]);
        $claude->response(['input' => 'Again.']);
        $this->assertFalse(isset($this->sent[0]['body']['fallbacks']));

        // Another refusal of the request is not one to work around.
        $this->sent = [];
        $this->answers[] = self::error(400, 'invalid_request_error', 'messages: text content blocks must be non-empty');
        $failure = $this->assertThrows(AiFailure::class, fn () => $this->claude()->response(['input' => 'Fill.']));
        $this->assertSame('messages: text content blocks must be non-empty', $failure->detail);
        $this->assertSame(1, count($this->sent));
    }

    public function testWebToolsGoWithoutWhatTheModelDoesNotTake(): void
    {
        $this->answers[] = self::error(400, 'invalid_request_error', 'tools.1: web_fetch is not available for this model');
        $this->answers[] = self::error(400, 'invalid_request_error', 'tools.0: programmatic tool calling is not supported by this model');
        $this->answers[] = self::message([['type' => 'text', 'text' => 'ok']]);
        $this->claude()->response(['input' => 'Research.', 'tools' => [['type' => 'web_search']]]);
        $last = $this->sent[2]['body']['tools'];
        $this->assertSame([['type' => 'web_search_20260209', 'name' => 'web_search', 'max_uses' => 8, 'allowed_callers' => ['direct']]], $last);
        // Tools only OpenAI runs are never sent.
        $this->assertThrows(\LogicException::class, fn () => $this->claude()->response(['input' => 'Draw.', 'tools' => [['type' => 'image_generation']]]));
    }

    public function testAnthropicsErrorsAreExplained(): void
    {
        $cases = [
            [401, 'authentication_error', 'invalid x-api-key', 'anthropic_key_rejected'],
            [400, 'invalid_request_error', 'Your credit balance is too low to access the Anthropic API.', 'anthropic_quota'],
            [429, 'rate_limit_error', 'Number of request tokens has exceeded your per-minute rate limit', 'rate_limited'],
            [529, 'overloaded_error', 'Overloaded', 'rate_limited'],
            [404, 'not_found_error', 'model: claude-opus-9', 'request_failed'],
        ];
        foreach ($cases as [$status, $type, $message, $reason]) {
            $this->answers[] = self::error($status, $type, $message);
            $failure = $this->assertThrows(AiFailure::class, fn () => $this->claude()->response(['input' => 'Fill.']));
            $this->assertSame($reason, $failure->reason, $message);
            $this->assertSame($message, $failure->detail);
        }
        $this->assertSame('request_failed', AiFailure::fromAnthropic(502, '<html>Bad gateway</html>')->reason);
        $this->assertSame('Anthropic answered HTTP 502', AiFailure::fromAnthropic(502, '<html>Bad gateway</html>')->detail);
    }

    public function testTheKeysModelsGiveTheNewestOpus(): void
    {
        $capable = ['structured_outputs' => ['supported' => true], 'effort' => ['supported' => true], 'thinking' => ['supported' => true,
            'types' => ['adaptive' => ['supported' => true], 'enabled' => ['supported' => false]]]];
        $older = ['structured_outputs' => ['supported' => true], 'effort' => ['supported' => false], 'thinking' => ['supported' => true,
            'types' => ['adaptive' => ['supported' => false], 'enabled' => ['supported' => true]]]];
        $this->answers[] = ['status' => 200, 'body' => (string) json_encode(['data' => [
            ['type' => 'model', 'id' => 'claude-fable-5-2', 'created_at' => '2026-11-20T00:00:00Z', 'capabilities' => $capable],
            ['type' => 'model', 'id' => 'claude-sonnet-5-5', 'created_at' => '2026-10-10T00:00:00Z', 'capabilities' => $capable],
            ['type' => 'model', 'id' => 'claude-opus-5-5', 'created_at' => '2026-10-01T00:00:00Z', 'capabilities' => $capable],
        ], 'has_more' => true, 'first_id' => 'claude-fable-5-2', 'last_id' => 'claude-opus-5-5'])];
        $this->answers[] = ['status' => 200, 'body' => (string) json_encode(['data' => [
            ['type' => 'model', 'id' => 'claude-opus-5', 'created_at' => '2026-05-01T00:00:00Z', 'capabilities' => $capable],
            ['type' => 'model', 'id' => 'claude-haiku-4-5-20251001', 'created_at' => '2025-10-01T00:00:00Z', 'capabilities' => $older],
            ['type' => 'model', 'id' => 'claude-3-haiku-20240307', 'created_at' => '2024-03-07T00:00:00Z',
                'capabilities' => ['structured_outputs' => ['supported' => false]]],
            ['type' => 'model', 'id' => 'claude-mystery', 'created_at' => '2026-12-01T00:00:00Z'],
        ], 'has_more' => false, 'last_id' => 'claude-mystery'])];
        $models = $this->claude()->models();
        $this->assertSame([null, null], array_column($this->sent, 'body'));
        $this->assertSame(['https://api.anthropic.com/v1/models?limit=1000', 'https://api.anthropic.com/v1/models?limit=1000&after_id=claude-opus-5-5'],
            array_column($this->sent, 'url'));

        $choices = ClaudeModels::choices($models);
        // Newest first; a model that can't answer with a schema is left out, one the list says nothing about is kept.
        $this->assertSame(['claude-mystery', 'claude-fable-5-2', 'claude-sonnet-5-5', 'claude-opus-5-5', 'claude-opus-5', 'claude-haiku-4-5-20251001'],
            array_column($choices, 'id'));
        $this->assertSame([true, true, true, true, true, false], array_column($choices, 'reasoning'));
        $this->assertSame([true, true, true, true, true, false], array_column($choices, 'adaptive'));
        // "The newest" is the newest Opus, whatever came out after it.
        $this->assertSame('claude-opus-5-5', ClaudeModels::newest($choices));
        $this->assertSame('claude-sonnet-5-5', ClaudeModels::newest(array_slice($choices, 2, 1)));
        $this->assertSame(null, ClaudeModels::newest([]));
    }

    private function claude(string $model = 'claude-opus-5-5', ?string $effort = 'medium', bool $adaptive = true): Claude
    {
        return new Claude('sk-ant-test', function (string $url, string $apiKey, string|array|null $body, int $maxBytes): array {
            $this->sent[] = ['url' => $url, 'apiKey' => $apiKey, 'body' => is_string($body) ? json_decode($body, true) : null];
            return array_shift($this->answers) ?? ['status' => 500, 'body' => '{"type":"error","error":{"type":"api_error","message":"No answer prepared"}}'];
        }, $model, $effort, $adaptive);
    }

    private static function message(array $content, string $stop = 'end_turn', ?array $details = null): array
    {
        return ['status' => 200, 'body' => (string) json_encode(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
            'content' => $content, 'stop_reason' => $stop, 'stop_details' => $details, 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]])];
    }

    private static function error(int $status, string $type, string $message): array
    {
        return ['status' => $status, 'body' => (string) json_encode(['type' => 'error', 'error' => ['type' => $type, 'message' => $message]])];
    }
}

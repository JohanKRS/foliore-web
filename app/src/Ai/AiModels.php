<?php

declare(strict_types=1);

namespace Foliore\Ai;

/**
 * Which OpenAI models write the text and draw the covers. The choices come
 * from the models the person's API key lists, so a new model shows up
 * without a new Foliore; "newest" picks the latest of each family when the
 * request is made.
 */
final class AiModels
{
    /** How hard a reasoning model thinks: longer, and dearer, but better text. */
    public const EFFORTS = ['low', 'medium', 'high'];
    public const DEFAULT_EFFORT = 'medium';
    /** The Images API's quality; auto lets the model choose. */
    public const QUALITIES = ['auto', 'low', 'medium', 'high'];
    public const DEFAULT_QUALITY = 'auto';
    /**
     * Only when the key cannot list its models (a key restricted to some
     * endpoints): the models Foliore was last tested with.
     */
    public const FALLBACK_TEXT = 'gpt-5.5';
    public const FALLBACK_IMAGE = 'gpt-image-1.5';
    /** Books one batch request fills in, by effort, so a request ends before the server's time limit. */
    public const BATCH_BOOKS = ['low' => 4, 'medium' => 3, 'high' => 2];

    /** Models that can't write the book's details with web search and a JSON answer. */
    private const NOT_TEXT = ['image', 'audio', 'realtime', 'tts', 'transcribe', 'search', 'embedding', 'moderation',
        'codex', 'instruct', 'deep-research', 'computer-use', 'chat', 'nano', 'pro', 'oss', 'preview'];

    /**
     * The text models, newest family first, and the image models, from the
     * Models API's list.
     *
     * @param list<array{id: string, created: int}> $models
     * @return array{text: list<array{id: string, reasoning: bool}>, image: list<array{id: string}>}
     */
    public static function choices(array $models): array
    {
        $text = [];
        $image = [];
        foreach ($models as $model) {
            $id = $model['id'];
            if (!self::validId($id) || preg_match('/-\d{4}-\d{2}-\d{2}$/', $id) === 1) {
                continue;
            }
            if (preg_match('/^(chatgpt-)?gpt-image(-|$)/', $id) === 1) {
                $image[] = $model;
            } elseif (self::isText($id)) {
                $text[] = $model;
            }
        }
        usort($text, [self::class, 'newestFirst']);
        usort($image, [self::class, 'newestFirst']);
        return [
            'text' => array_map(static fn (array $model): array => ['id' => $model['id'], 'reasoning' => self::reasons($model['id'])], $text),
            'image' => array_map(static fn (array $model): array => ['id' => $model['id']], $image),
        ];
    }

    /**
     * The newest flagship of the list ("gpt-6" before "gpt-5.5" and before
     * "gpt-6-mini"), or else its first model; null for an empty list.
     *
     * @param list<array{id: string}> $choices as choices() sorts them
     */
    public static function newest(array $choices): ?string
    {
        foreach ($choices as $choice) {
            if (preg_match('/^(gpt|gpt-image)-\d+(\.\d+)*$/', $choice['id']) === 1) {
                return $choice['id'];
            }
        }
        return $choices[0]['id'] ?? null;
    }

    /** Models with a reasoning effort: GPT-5 and later, and the o-series. */
    public static function reasons(string $id): bool
    {
        if (preg_match('/^o\d/', $id) === 1) {
            return true;
        }
        $version = self::version($id);
        return $version !== null && version_compare($version, '5', '>=');
    }

    public static function validId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,99}$/', $id) === 1;
    }

    public static function batchBooks(string $effort, bool $reasoning): int
    {
        return $reasoning ? (self::BATCH_BOOKS[$effort] ?? 3) : 4;
    }

    private static function isText(string $id): bool
    {
        if (preg_match('/^(gpt-\d|o[3-9])/', $id) !== 1) {
            return false;
        }
        foreach (self::NOT_TEXT as $word) {
            if (preg_match('/(^|-)' . preg_quote($word, '/') . '(-|$)/', $id) === 1) {
                return false;
            }
        }
        $version = self::version($id);
        // GPT-4o, GPT-4.1 and later answer with a JSON schema and search the web; GPT-4 and 3.5 do not.
        return $version === null || str_starts_with($id, 'gpt-4o') || version_compare($version, '4.1', '>=');
    }

    /** "5.5" for gpt-5.5-mini, "1.5" for gpt-image-1.5, null for o3. */
    private static function version(string $id): ?string
    {
        return preg_match('/^(?:chatgpt-)?gpt-(?:image-)?(\d+(?:\.\d+)*)/', $id, $match) === 1 ? $match[1] : null;
    }

    /** Higher versions first; within one, the flagship before its variants, then the newest. */
    private static function newestFirst(array $a, array $b): int
    {
        $versions = version_compare(self::version($b['id']) ?? '0', self::version($a['id']) ?? '0');
        if ($versions !== 0) {
            return $versions;
        }
        $flagship = (int) (preg_match('/^(gpt|gpt-image)-\d+(\.\d+)*$/', $b['id']) === 1) <=> (int) (preg_match('/^(gpt|gpt-image)-\d+(\.\d+)*$/', $a['id']) === 1);
        return $flagship ?: (($b['created'] ?? 0) <=> ($a['created'] ?? 0)) ?: strcmp($a['id'], $b['id']);
    }
}

<?php

declare(strict_types=1);

namespace Foliore\Ai;

/**
 * Which Gemini models write the text and draw the covers, from the models
 * the person's Google API key lists, so a new model shows up without a new
 * Foliore. The list has no dates: the newest is the highest version, and
 * within one the most capable model ("gemini-4-carbon" before "-neon" and
 * "-hydrogen", "pro" before "flash" and "flash-lite"). The image models are
 * Nano Banana's, the newest first ("gemini-nano-banana-3").
 */
final class GeminiModels
{
    /** The tiers of a version, most capable first; a word not here comes after them. Argon was retired for Carbon. */
    private const TIERS = ['carbon' => 0, 'neon' => 1, 'pro' => 1, 'hydrogen' => 2, 'flash' => 3, 'flash-lite' => 4, 'argon' => 8];
    private const UNKNOWN_TIER = 5;
    /** Models made for something else than the book's details and the covers' text. */
    private const NOT_TEXT = ['image', 'tts', 'live', 'embedding', 'audio', 'transcribe', 'lyria', 'robotics', 'computer-use', 'deep-research',
        'omni', 'genie', 'veo', 'imagen', 'nano-banana', 'native', 'dialog', 'aqa', 'learnlm', 'thinking-exp', 'exp', 'latest', 'customtools'];

    /**
     * The text models, newest first, each with whether it thinks (and so
     * takes a thinking level), and the image models, newest first.
     *
     * @param list<array{id: string, methods: ?list<string>, thinking: ?bool}> $models as Gemini::models() lists them
     * @return array{text: list<array{id: string, reasoning: bool}>, image: list<array{id: string}>, voice: list<array{id: string}>}
     */
    public static function choices(array $models): array
    {
        $text = [];
        $older = [];
        $image = [];
        $voice = [];
        foreach ($models as $model) {
            $id = $model['id'];
            if (!str_starts_with($id, 'gemini-') || !AiModels::validId($id) || preg_match('/-\d{2}-\d{2,4}$|-\d{3}$/', $id) === 1) {
                continue;
            }
            if (self::isVoice($id)) {
                // The models that talk in the voice conversation (the Live API).
                $voice[] = ['id' => $id];
                continue;
            }
            if (is_array($model['methods'] ?? null) && !in_array('generateContent', $model['methods'], true)) {
                continue;
            }
            if (self::isImage($id)) {
                $image[] = ['id' => $id];
                continue;
            }
            foreach (self::NOT_TEXT as $word) {
                if (preg_match('/(^|-)' . preg_quote($word, '/') . '(-|$)/', $id) === 1) {
                    continue 2;
                }
            }
            $version = self::version($id);
            if ($version === null) {
                continue;
            }
            // Gemini 3 and later answer with a JSON schema while they search Google; the ones before only if asked in words.
            $choice = ['id' => $id, 'reasoning' => $model['thinking'] ?? version_compare($version, '2.5', '>=')];
            if (version_compare($version, '3', '>=')) {
                $text[] = $choice;
            } else {
                $older[] = $choice;
            }
        }
        $text = $text !== [] ? $text : $older;
        usort($text, [self::class, 'newestText']);
        usort($image, static fn (array $a, array $b): int => (self::imageRank($b['id']) <=> self::imageRank($a['id'])) ?: strcmp($a['id'], $b['id']));
        usort($voice, static fn (array $a, array $b): int => version_compare(self::version($b['id']) ?? '0', self::version($a['id']) ?? '0')
            ?: (self::preview($a['id']) <=> self::preview($b['id'])) ?: strcmp($a['id'], $b['id']));
        return ['text' => array_values($text), 'image' => array_values($image), 'voice' => array_values($voice)];
    }

    /**
     * Whether a model talks in a voice conversation: a Live model
     * ("gemini-4-live", "gemini-3.8-live"); not the ones that only
     * translate or write down what is said, nor those that only call tools
     * without waiting for them (extended thinking).
     */
    public static function isVoice(string $id): bool
    {
        return preg_match('/(^|-)live(-|$)/', $id) === 1 && preg_match('/translate|transcribe|extended-thinking|robotics/', $id) !== 1;
    }

    /** The newest voice model of the list that is not a preview, or else its first. @param list<array{id: string}> $choices */
    public static function newestVoice(array $choices): ?string
    {
        return self::newestImage($choices);
    }

    /** Whether a voice model waits for the tools' answers when asked (BLOCKING): Gemini 3.8 Live and later. */
    public static function waitsForTools(string $id): bool
    {
        $version = self::version($id);
        return $version !== null && version_compare($version, '3.8', '>=');
    }

    /**
     * The newest text model of the list that is not a preview, or else its
     * first; null for an empty list.
     *
     * @param list<array{id: string}> $choices as choices() sorts them
     */
    public static function newest(array $choices): ?string
    {
        foreach ($choices as $choice) {
            if (!self::preview($choice['id']) && self::tier($choice['id']) !== self::TIERS['argon']) {
                return $choice['id'];
            }
        }
        return $choices[0]['id'] ?? null;
    }

    /**
     * The models to write with when the newest can't be used with the
     * key's plan (only paid plans have the most capable): the others of the
     * newest version that are not previews, in order.
     *
     * @param list<array{id: string}> $choices as choices() sorts them
     * @return list<string>
     */
    public static function stepDown(array $choices, string $model): array
    {
        $version = self::version($model);
        $next = [];
        foreach ($choices as $choice) {
            $id = $choice['id'];
            if ($id !== $model && !self::preview($id) && self::version($id) === $version && self::tier($id) > self::tier($model) && self::tier($id) < self::TIERS['argon']) {
                $next[] = $id;
            }
        }
        return $next;
    }

    /** The newest image model of the list that is not a preview, or else its first. @param list<array{id: string}> $choices */
    public static function newestImage(array $choices): ?string
    {
        foreach ($choices as $choice) {
            if (!self::preview($choice['id'])) {
                return $choice['id'];
            }
        }
        return $choices[0]['id'] ?? null;
    }

    /** Whether a model draws images: Nano Banana ("gemini-nano-banana-3", "gemini-3.1-flash-image"). */
    public static function isImage(string $id): bool
    {
        return str_contains($id, 'nano-banana') || preg_match('/-image(-|$)/', $id) === 1;
    }

    /** "4" for gemini-4-carbon, "3.1" for gemini-3.1-pro-preview, null for gemini-flash-latest. */
    private static function version(string $id): ?string
    {
        return preg_match('/^gemini-(\d+(?:\.\d+)*)-/', $id, $match) === 1 ? $match[1] : null;
    }

    /** The tier after the version: carbon, pro, flash-lite… */
    private static function tier(string $id): int
    {
        if (preg_match('/^gemini-\d+(?:\.\d+)*-([a-z]+(?:-lite)?)/', $id, $match) !== 1) {
            return self::UNKNOWN_TIER;
        }
        return self::TIERS[$match[1]] ?? self::UNKNOWN_TIER;
    }

    private static function preview(string $id): bool
    {
        return preg_match('/(^|-)(preview|experimental)(-|$)/', $id) === 1;
    }

    /** Higher versions first; within one, the most capable, the released before previews. */
    private static function newestText(array $a, array $b): int
    {
        return version_compare(self::version($b['id']) ?? '0', self::version($a['id']) ?? '0')
            ?: (self::tier($a['id']) <=> self::tier($b['id']))
            ?: (self::preview($a['id']) <=> self::preview($b['id']))
            ?: strcmp($a['id'], $b['id']);
    }

    /**
     * How new an image model is: the Nano Banana names first, by their
     * number; then the ones named after a Gemini version, by it, the Pro
     * before Flash and Flash-Lite; previews after the released.
     */
    private static function imageRank(string $id): float
    {
        $preview = self::preview($id) ? -0.001 : 0.0;
        if (preg_match('/nano-banana-(\d+(?:\.\d+)?)/', $id, $match) === 1) {
            return 1000 + (float) $match[1] + $preview;
        }
        $version = self::version($id);
        if ($version === null) {
            return $preview;
        }
        $tier = str_contains($id, '-flash-lite-') ? 0.0 : (str_contains($id, '-pro-') ? 0.02 : 0.01);
        return (float) $version + $tier + $preview;
    }
}

<?php

declare(strict_types=1);

namespace Foliore\Ai;

/**
 * Which Claude models can write the text, from the models the person's
 * Anthropic API key lists, so a new model shows up without a new Foliore.
 * "The newest" is the newest Opus, the family made for this kind of work;
 * the others (Fable, Sonnet, Haiku) are there to choose.
 */
final class ClaudeModels
{
    /**
     * The models that answer with a JSON schema, newest first, each with
     * whether it takes an effort and thinks as it needs.
     *
     * @param list<array{id: string, created: int, capabilities: ?array}> $models as Claude::models() lists them
     * @return list<array{id: string, reasoning: bool, adaptive: bool}>
     */
    public static function choices(array $models): array
    {
        $usable = array_values(array_filter($models, static function (array $model): bool {
            $capabilities = $model['capabilities'] ?? null;
            return str_starts_with($model['id'], 'claude-') && AiModels::validId($model['id'])
                && self::supported($capabilities, ['structured_outputs']) !== false;
        }));
        usort($usable, static fn (array $a, array $b): int => ($b['created'] <=> $a['created']) ?: strcmp($a['id'], $b['id']));
        return array_map(static fn (array $model): array => [
            'id' => $model['id'],
            'reasoning' => self::supported($model['capabilities'] ?? null, ['effort']) !== false,
            'adaptive' => self::supported($model['capabilities'] ?? null, ['thinking', 'types', 'adaptive']) !== false,
        ], $usable);
    }

    /**
     * The newest Opus of the list, or else its first model; null for an
     * empty list.
     *
     * @param list<array{id: string}> $choices as choices() sorts them
     */
    public static function newest(array $choices): ?string
    {
        foreach ($choices as $choice) {
            if (str_starts_with($choice['id'], 'claude-opus-')) {
                return $choice['id'];
            }
        }
        return $choices[0]['id'] ?? null;
    }

    /**
     * Whether a model has a capability, as the Models API says at the end
     * of the path; null when the list does not say.
     *
     * @param list<string> $path
     */
    private static function supported(?array $capabilities, array $path): ?bool
    {
        $node = $capabilities;
        foreach ($path as $key) {
            if (!is_array($node) || !is_array($node[$key] ?? null)) {
                return null;
            }
            $node = $node[$key];
        }
        return is_bool($node['supported'] ?? null) ? $node['supported'] : null;
    }
}

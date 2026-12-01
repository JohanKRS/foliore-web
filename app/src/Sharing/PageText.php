<?php

declare(strict_types=1);

namespace Foliore\Sharing;

/**
 * The interface's text for a page the server writes itself: the same files
 * the browser loads (assets/i18n), with English for whatever is missing.
 */
final class PageText
{
    /** @var array<string, string> */
    private array $strings;
    /** @var array<string, string> */
    private array $english;

    public function __construct(string $root, string $language)
    {
        $this->english = self::load($root, 'en');
        $this->strings = $language === 'en' ? $this->english : self::load($root, $language);
    }

    /** As the browser's t(): {name} is replaced, and a count picks key.one or key.other first. */
    public function get(string $key, array $params = []): string
    {
        $text = null;
        if (isset($params['count']) && is_int($params['count'])) {
            $form = $params['count'] === 1 ? 'one' : 'other';
            $text = $this->strings["$key.$form"] ?? $this->english["$key.$form"] ?? $this->strings["$key.other"] ?? $this->english["$key.other"] ?? null;
        }
        $text ??= $this->strings[$key] ?? $this->english[$key] ?? $key;
        return (string) preg_replace_callback('/\{(\w+)\}/', static fn (array $match): string => array_key_exists($match[1], $params) ? (string) $params[$match[1]] : $match[0], $text);
    }

    /** @return array<string, string> */
    private static function load(string $root, string $language): array
    {
        $json = @file_get_contents($root . '/assets/i18n/' . $language . '.json');
        $data = $json === false ? null : json_decode($json, true);
        return is_array($data) ? array_filter($data, 'is_string') : [];
    }
}

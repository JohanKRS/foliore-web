<?php

declare(strict_types=1);

namespace Foliore\Metadata;

/**
 * MetadataLanguages.code: the BCP 47 code of a language as catalogs write it
 * ("eng", "/languages/fre", "English", "Português", "pt_BR", "zh-Hant").
 */
final class Languages
{
    /** @var array<string, string>|null */
    private static ?array $table = null;

    public static function code(?string $value): ?string
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }
        $slash = strrpos($raw, '/');
        $clean = str_replace('_', '-', $slash === false ? $raw : substr($raw, $slash + 1));
        self::$table ??= require __DIR__ . '/LanguageTable.php';
        $known = self::$table[trim(Text::fold($clean))] ?? null;
        if ($known !== null) {
            return $known;
        }
        // Regional and script names, as a code with subtags.
        $parts = explode('-', $clean);
        $base = self::$table[trim(Text::fold($parts[0]))] ?? null;
        if ($base === null || count($parts) < 2) {
            return null;
        }
        $tag = [$base];
        foreach (array_slice($parts, 1) as $part) {
            if (preg_match('/^[A-Za-z0-9]{2,8}$/', $part) !== 1) {
                return null;
            }
            $tag[] = match (true) {
                strlen($part) === 4 && ctype_alpha($part) => ucfirst(strtolower($part)),
                strlen($part) === 2 && ctype_alpha($part), strlen($part) === 3 && ctype_digit($part) => strtoupper($part),
                default => strtolower($part),
            };
        }
        return implode('-', $tag);
    }

    /** MetadataSearchRules.language: only the language itself, for comparing. */
    public static function base(?string $value): ?string
    {
        $code = self::code($value);
        return $code === null ? null : explode('-', $code)[0];
    }
}

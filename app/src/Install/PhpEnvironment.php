<?php

declare(strict_types=1);

namespace Foliore\Install;

use Foliore\Background\Spawn;
use Foliore\Http\HttpError;
use Foliore\Storage\Settings;

/**
 * The PHP this copy of Foliore runs on, after it was installed. Hosts change
 * it: choosing another PHP version in the control panel often brings that
 * version's own list of extensions, and an extension turned off that way
 * otherwise only shows as "Something went wrong" when a book or a cover is
 * opened (sodium opens every book file).
 *
 * - missing(): the extensions Foliore can't work without that are off.
 * - forError(): the extensions behind an error, so the answer names them.
 * - observe(): the last change of PHP's version or extensions, kept in the
 *   installation's settings, for Settings › Updates › Installation and the
 *   administrators' banner.
 */
final class PhpEnvironment
{
    public const SETTING = 'php.environment';

    /** The start of a function's name, by the extension that brings it. */
    private const FUNCTIONS = [
        'sodium_' => 'sodium', 'zip_' => 'zip', 'mb_' => 'mbstring', 'curl_' => 'curl', 'openssl_' => 'openssl',
        'finfo_' => 'fileinfo', 'mime_content_type' => 'fileinfo', 'image' => 'gd', 'json_' => 'json',
        'grapheme_' => 'intl', 'normalizer_' => 'intl', 'collator_' => 'intl', 'idn_to_' => 'intl', 'transliterator_' => 'intl',
    ];
    private const CLASSES = [
        'ZipArchive' => 'zip', 'DOMDocument' => 'dom', 'DOMXPath' => 'dom', 'DOMElement' => 'dom', 'DOMNode' => 'dom',
        'PDO' => 'pdo_sqlite', 'CurlHandle' => 'curl', 'finfo' => 'fileinfo', 'GdImage' => 'gd', 'Normalizer' => 'intl',
        'Collator' => 'intl', 'IntlDateFormatter' => 'intl', 'NumberFormatter' => 'intl', 'Locale' => 'intl', 'Transliterator' => 'intl',
    ];
    /** The start of a constant's name, by the extension that brings it. */
    private const CONSTANTS = [
        'SODIUM_' => 'sodium', 'CURL' => 'curl', 'OPENSSL_' => 'openssl', 'MB_' => 'mbstring', 'FILEINFO_' => 'fileinfo',
        'IMG_' => 'gd', 'LIBXML_' => 'dom', 'XML_' => 'dom', 'JSON_' => 'json',
    ];

    /** For tests: which extensions count as on, instead of extension_loaded(). */
    public static ?\Closure $loaded = null;

    public static function isLoaded(string $extension): bool
    {
        return self::$loaded !== null ? (bool) (self::$loaded)($extension) : extension_loaded($extension);
    }

    /** The extensions Foliore can't work without that this PHP lacks. @return list<string> */
    public static function missing(): array
    {
        return array_values(array_filter(Requirements::REQUIRED_EXTENSIONS, static fn (string $extension): bool => !self::isLoaded($extension)));
    }

    /**
     * The extensions behind an error: the one whose function, class or
     * constant PHP didn't know, and any Foliore needs that is off (the likely
     * cause of anything else going wrong). Empty when every one is on.
     *
     * @return list<string>
     */
    public static function forError(\Throwable $error): array
    {
        $found = [];
        for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
            $extension = self::extensionOf($cause);
            if ($extension !== null && !self::isLoaded($extension)) {
                $found[] = $extension;
            }
        }
        return array_values(array_unique([...$found, ...self::missing()]));
    }

    /** The answer for an error that missing extensions explain, or null. */
    public static function error(\Throwable $error): ?HttpError
    {
        if ($error instanceof HttpError) {
            return null;
        }
        $missing = self::forError($error);
        return $missing === [] ? null : self::missingError($missing);
    }

    /** @param non-empty-list<string> $missing */
    public static function missingError(array $missing): HttpError
    {
        return new HttpError(503, 'php_extension_missing', self::sentence($missing), [
            'extensions' => $missing,
            'list' => implode(', ', $missing),
            'count' => count($missing),
        ]);
    }

    /** The same, in English, for a page that has no translations. @param non-empty-list<string> $missing */
    public static function sentence(array $missing): string
    {
        $list = implode(', ', $missing);
        return count($missing) === 1
            ? "This server's PHP is missing its $list extension. Turn it on in the PHP settings of your hosting (changing the PHP version can turn extensions off), then reload the page."
            : "This server's PHP is missing its $list extensions. Turn them on in the PHP settings of your hosting (changing the PHP version can turn extensions off), then reload the page.";
    }

    /** What is looked at: PHP's version and which of the extensions Foliore uses are on. @return array{php: string, extensions: list<string>} */
    public static function snapshot(): array
    {
        $on = array_values(array_filter(
            [...Requirements::REQUIRED_EXTENSIONS, ...Requirements::RECOMMENDED_EXTENSIONS],
            static fn (string $extension): bool => self::isLoaded($extension),
        ));
        sort($on);
        return ['php' => PHP_VERSION, 'extensions' => $on];
    }

    /**
     * The last change of PHP's version or extensions, noticed now or before:
     * when (at), the versions (from, to), the extensions turned off and on,
     * and whether an administrator has seen it in Settings › Updates. Null
     * while nothing changed since Foliore first looked.
     *
     * @return array{at: int, from: string, to: string, off: list<string>, on: list<string>, seen: bool}|null
     */
    public static function observe(Settings $settings, int $now): ?array
    {
        $current = self::snapshot();
        $kept = self::kept($settings);
        if ($kept !== null && $kept['now'] === $current) {
            return $kept['change'];
        }
        $before = $kept['now'] ?? null;
        $change = $before === null ? null : [
            'at' => $now,
            'from' => $before['php'],
            'to' => $current['php'],
            'off' => array_values(array_diff($before['extensions'], $current['extensions'])),
            'on' => array_values(array_diff($current['extensions'], $before['extensions'])),
            'seen' => false,
        ];
        // Changed again before anyone looked: one change, from what was there before the first.
        // What went off is shown while it is still off; what came back after going off is no news.
        if ($change !== null && $kept['change'] !== null && !$kept['change']['seen']) {
            $earlier = $kept['change'];
            $change['from'] = $earlier['from'];
            $change['off'] = array_values(array_diff(array_unique([...$earlier['off'], ...$change['off']]), $current['extensions']));
            $change['on'] = array_values(array_diff(array_unique([...$earlier['on'], ...$change['on']]), $earlier['off'], $change['off']));
        }
        $settings->set(self::SETTING, json_encode(['now' => $current, 'change' => $change], JSON_THROW_ON_ERROR));
        return $change;
    }

    /** An administrator opened Settings › Updates: the change stops showing in the banner. */
    public static function seen(Settings $settings): void
    {
        $kept = self::kept($settings);
        if ($kept !== null && $kept['change'] !== null && !$kept['change']['seen']) {
            $kept['change']['seen'] = true;
            $settings->set(self::SETTING, json_encode($kept, JSON_THROW_ON_ERROR));
        }
    }

    /**
     * For the administrators' banner: the extensions Foliore uses that a
     * change of PHP turned off and that are still off, until one of them
     * opens Settings › Updates. Those Foliore needs show to everyone anyway.
     *
     * @return list<string>
     */
    public static function turnedOff(Settings $settings, int $now): array
    {
        $change = self::observe($settings, $now);
        if ($change === null || $change['seen']) {
            return [];
        }
        return array_values(array_filter($change['off'], static fn (string $extension): bool => !self::isLoaded($extension)
            && !in_array($extension, Requirements::REQUIRED_EXTENSIONS, true)));
    }

    /**
     * What Settings › Updates › Installation shows: the checks of the
     * installer (without the folder one, which only matters to install), the
     * command line PHP that runs AI requests in the background, and the last
     * change.
     *
     * @return array{version: string, items: list<array{id: string, ok: bool, required: bool, value: string, why?: string}>, change: ?array}
     */
    public static function report(string $root, string $dataDir, bool $separateProcess, Settings $settings, int $now): array
    {
        $items = array_values(array_filter(
            Requirements::check($root),
            static fn (array $item): bool => $item['id'] !== 'root_writable',
        ));
        // 'separate_process' => false in config.php keeps AI requests in the web server on purpose.
        if ($separateProcess) {
            $why = Spawn::unavailable() ?? Spawn::lastFailure($dataDir);
            $items[] = ['id' => 'background', 'ok' => $why === null, 'required' => false, 'value' => Spawn::php() ?? '—'] + ($why === null ? [] : ['why' => $why]);
        }
        if (self::$loaded !== null) {
            foreach ($items as &$item) {
                if (str_starts_with($item['id'], 'ext_')) {
                    $item['ok'] = self::isLoaded($item['value']);
                }
            }
            unset($item);
        }
        return ['version' => PHP_VERSION, 'items' => $items, 'change' => self::observe($settings, $now)];
    }

    /** @return array{now: array{php: string, extensions: list<string>}, change: ?array}|null */
    private static function kept(Settings $settings): ?array
    {
        $kept = json_decode((string) $settings->get(self::SETTING, ''), true);
        if (!is_array($kept) || !is_array($kept['now'] ?? null) || !is_string($kept['now']['php'] ?? null) || !is_array($kept['now']['extensions'] ?? null)) {
            return null;
        }
        $change = $kept['change'] ?? null;
        $valid = is_array($change) && is_int($change['at'] ?? null) && is_string($change['from'] ?? null) && is_string($change['to'] ?? null)
            && is_array($change['off'] ?? null) && is_array($change['on'] ?? null) && is_bool($change['seen'] ?? null);
        return [
            'now' => ['php' => $kept['now']['php'], 'extensions' => array_values(array_filter($kept['now']['extensions'], 'is_string'))],
            'change' => $valid ? [
                'at' => $change['at'],
                'from' => $change['from'],
                'to' => $change['to'],
                'off' => array_values(array_filter($change['off'], 'is_string')),
                'on' => array_values(array_filter($change['on'], 'is_string')),
                'seen' => $change['seen'],
            ] : null,
        ];
    }

    private static function extensionOf(\Throwable $error): ?string
    {
        if ($error instanceof \PDOException) {
            return str_contains($error->getMessage(), 'could not find driver') ? 'pdo_sqlite' : null;
        }
        if (!$error instanceof \Error) {
            return null;
        }
        $message = $error->getMessage();
        // In a namespace, PHP names the function or constant as namespace\name.
        if (preg_match('/^Call to undefined function (?:[\w\\\\]*\\\\)?(\w+)\(\)/', $message, $match) === 1) {
            return self::byPrefix(strtolower($match[1]), self::FUNCTIONS);
        }
        if (preg_match('/^Undefined constant "(?:[\w\\\\]*\\\\)?(\w+)"/', $message, $match) === 1) {
            return self::byPrefix($match[1], self::CONSTANTS);
        }
        if (preg_match('/^Class "(?:[\w\\\\]*\\\\)?(\w+)" not found/', $message, $match) === 1) {
            return self::CLASSES[$match[1]] ?? null;
        }
        return null;
    }

    /** @param array<string, string> $prefixes */
    private static function byPrefix(string $name, array $prefixes): ?string
    {
        foreach ($prefixes as $prefix => $extension) {
            if (str_starts_with($name, $prefix)) {
                return $extension;
            }
        }
        return null;
    }
}

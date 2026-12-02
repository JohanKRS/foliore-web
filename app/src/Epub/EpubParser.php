<?php

declare(strict_types=1);

namespace Foliore\Epub;

/**
 * Reads an EPUB's package document the way the Android app does
 * (shared/src/commonMain/kotlin/com/foliore/shared/epub/EpubParser.kt), so the
 * same file gives the same metadata on both. It reads the OPF with tolerant
 * patterns rather than a strict XML parser, because many real EPUBs are not
 * well-formed. Differences from the app, all on the lenient side: numeric
 * character references are decoded, hrefs are URL-decoded, and OPFs in a
 * declared non-UTF-8 encoding are converted.
 */
final class EpubParser
{
    public const EPUB_MIME_TYPE = 'application/epub+zip';
    private const CONTAINER_PATH = 'META-INF/container.xml';
    private const COVER_IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'avif', 'heif', 'heic'];
    private const NS = '(?:[A-Za-z0-9_-]+:)?';

    /**
     * @return array{
     *   isReadable: bool,
     *   metadata: array{title: ?string, authors: list<string>, language: ?string, identifier: ?string, identifiers: array<string, string>, isbn: ?string, description: ?string, publisher: ?string, publishedDate: ?string},
     *   technical: array{epubVersion: ?string, opfPath: string, navPath: ?string, ncxPath: ?string, coverHref: ?string, packageIdentifier: ?string, hasNav: bool, hasNcx: bool, manifestItemCount: int, spineItemCount: int, warnings: list<string>, errors: list<string>},
     *   coverPath: ?string
     * }
     */
    public function parse(EpubArchive $archive): array
    {
        @ini_set('pcre.backtrack_limit', '10000000');
        $warnings = [];
        $errors = [];

        $mimetype = $archive->readText('mimetype');
        if ($mimetype !== null && trim($mimetype) !== self::EPUB_MIME_TYPE) {
            $warnings[] = 'Unexpected mimetype: ' . self::utf8(trim($mimetype));
        }

        $containerXml = $archive->readText(self::CONTAINER_PATH);
        if ($containerXml === null) {
            return self::failed(['Missing META-INF/container.xml']);
        }
        $opfPath = self::findRootfilePath(self::utf8($containerXml));
        if ($opfPath === null) {
            return self::failed(['No OPF rootfile declared in container.xml']);
        }
        $opfXml = $archive->readText($opfPath);
        if ($opfXml === null) {
            return self::failed(['OPF file not found: ' . $opfPath], $opfPath);
        }
        $opfXml = self::xmlToUtf8($opfXml);

        $packageAttrs = self::firstTagAttributes($opfXml, 'package');
        $manifest = self::parseManifestItems($opfXml, $opfPath);
        $spineIds = self::parseSpineIds($opfXml);
        $cover = self::findCoverItem($opfXml, $manifest, $opfPath, $archive);
        $nav = null;
        $ncx = null;
        foreach ($manifest as $item) {
            if ($nav === null && self::containsToken($item['properties'], 'nav')) {
                $nav = $item;
            }
            if ($ncx === null && ($item['mediaType'] === 'application/x-dtbncx+xml' || str_ends_with(strtolower($item['href']), '.ncx'))) {
                $ncx = $item;
            }
        }

        $identifiers = self::parseIdentifiers($opfXml);
        $isbn = null;
        foreach ($identifiers as $value) {
            $isbn = self::extractIsbn($value);
            if ($isbn !== null) {
                break;
            }
        }
        $identifier = $identifiers === [] ? null : (string) reset($identifiers);
        $metadata = [
            'title' => self::tagText($opfXml, 'title'),
            'authors' => self::tagTexts($opfXml, 'creator'),
            'language' => self::tagText($opfXml, 'language'),
            'identifier' => $identifier,
            'identifiers' => $identifiers,
            'isbn' => $isbn,
            'description' => self::tagText($opfXml, 'description'),
            'publisher' => self::tagText($opfXml, 'publisher'),
            'publishedDate' => self::publicationDate($opfXml),
        ];

        return [
            'isReadable' => $errors === [],
            'metadata' => $metadata,
            'technical' => [
                'epubVersion' => $packageAttrs === null ? null : self::attr($packageAttrs, 'version'),
                'opfPath' => $opfPath,
                'navPath' => $nav['resolvedHref'] ?? null,
                'ncxPath' => $ncx['resolvedHref'] ?? null,
                'coverHref' => $cover['resolvedHref'] ?? null,
                'packageIdentifier' => $identifier,
                'hasNav' => $nav !== null,
                'hasNcx' => $ncx !== null,
                'manifestItemCount' => count($manifest),
                'spineItemCount' => count($spineIds),
                'warnings' => $warnings,
                'errors' => $errors,
            ],
            'coverPath' => $cover['resolvedHref'] ?? null,
        ];
    }

    /** Keeps the precision a catalog supplied, in an EPUB-compatible date format (PublicationDate.kt). */
    public static function publicationDateOrNull(?string $value): ?string
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})(?:-(\d{2}))?(?:[T ].*)?$/', $raw, $iso) === 1) {
            $day = isset($iso[3]) && $iso[3] !== '' ? (int) $iso[3] : null;
            if (checkdate((int) $iso[2], $day ?? 1, (int) $iso[1])) {
                return substr($raw, 0, $day === null ? 7 : 10);
            }
        }
        // Open Library's edition catalog also returns English month names.
        $words = preg_split('/\s+/', str_replace(',', ' ', strtolower($raw))) ?: [];
        $months = ['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'];
        $monthIndex = array_search($words[0] ?? '', $months, true);
        $last = (string) end($words);
        if ($monthIndex !== false && preg_match('/^\d{4}$/', $last) === 1 && count($words) >= 2 && count($words) <= 3) {
            $month = $monthIndex + 1;
            $year = (int) $last;
            $day = count($words) === 3 && preg_match('/^[+-]?\d+$/', $words[1]) === 1 ? (int) $words[1] : null;
            if ((count($words) === 2 || $day !== null) && checkdate($month, $day ?? 1, $year)) {
                $date = sprintf('%04d-%02d', $year, $month);
                return $day === null ? $date : sprintf('%s-%02d', $date, $day);
            }
        }
        return self::publicationYearOrNull($raw);
    }

    public static function publicationYearOrNull(?string $value): ?string
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }
        return preg_match('/\b(1[0-9]{3}|20[0-9]{2}|21[0-9]{2})\b/', $raw, $match) === 1 ? $match[0] : null;
    }

    public static function extractIsbn(string $value): ?string
    {
        $compact = strtoupper((string) preg_replace('/[^0-9Xx]/', '', $value));
        if (preg_match_all('/97[89]\d{10}/', $compact, $matches) > 0) {
            foreach ($matches[0] as $candidate) {
                if (self::isValidIsbn13($candidate)) {
                    return $candidate;
                }
            }
        }
        if (preg_match_all('/\d{9}[\dX]/', $compact, $matches) > 0) {
            foreach ($matches[0] as $candidate) {
                if (self::isValidIsbn10($candidate)) {
                    return $candidate;
                }
            }
        }
        return null;
    }

    public static function resolveRelative(string $basePath, string $href): string
    {
        $cleanHref = rawurldecode(explode('#', $href, 2)[0]);
        $slash = strrpos($basePath, '/');
        $base = $slash === false ? '' : substr($basePath, 0, $slash);
        $combined = trim($base) === '' ? $cleanHref : $base . '/' . $cleanHref;
        $parts = [];
        foreach (explode('/', $combined) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        return implode('/', $parts);
    }

    public static function attr(string $attrs, string $name): ?string
    {
        if (preg_match('/\b' . preg_quote($name, '/') . '\s*=\s*["\']([^"\']+)["\']/i', $attrs, $match) !== 1) {
            return null;
        }
        return self::cleanXmlText($match[1]);
    }

    /**
     * The book's text documents in reading order (the spine's XHTML and
     * HTML), as paths inside the archive; empty when the package can't be read.
     *
     * @return list<string>
     */
    public static function spinePaths(EpubArchive $archive): array
    {
        $containerXml = $archive->readText(self::CONTAINER_PATH);
        $opfPath = $containerXml === null ? null : self::findRootfilePath(self::utf8($containerXml));
        $opfXml = $opfPath === null ? null : $archive->readText($opfPath);
        if ($opfPath === null || $opfXml === null) {
            return [];
        }
        $opfXml = self::xmlToUtf8($opfXml);
        $byId = [];
        foreach (self::parseManifestItems($opfXml, $opfPath) as $item) {
            $byId[$item['id']] = $item;
        }
        $paths = [];
        foreach (self::parseSpineIds($opfXml) as $id) {
            $item = $byId[$id] ?? null;
            $type = strtolower((string) ($item['mediaType'] ?? ''));
            if ($item !== null && ($type === 'application/xhtml+xml' || $type === 'text/html' || preg_match('/\.x?html?$/i', $item['href']) === 1)
                && $archive->has($item['resolvedHref'])) {
                $paths[] = $item['resolvedHref'];
            }
        }
        return array_values(array_unique($paths));
    }

    public static function cleanXmlText(string $value): string
    {
        $text = (string) preg_replace('/<!\[CDATA\[(.*?)]]>/s', '$1', $value);
        $text = (string) preg_replace('/<[^>]+>/', ' ', $text);
        $text = str_replace(['&amp;', '&lt;', '&gt;', '&quot;', '&apos;'], ['&', '<', '>', '"', "'"], $text);
        $text = (string) preg_replace_callback('/&#(x[0-9a-fA-F]{1,6}|[0-9]{1,7});/', static function (array $match): string {
            $code = $match[1][0] === 'x' || $match[1][0] === 'X' ? hexdec(substr($match[1], 1)) : (int) $match[1];
            return $code > 0 && $code <= 0x10FFFF && ($code < 0xD800 || $code > 0xDFFF) ? mb_chr((int) $code, 'UTF-8') : $match[0];
        }, $text);
        $text = (string) preg_replace('/\s+/', ' ', $text);
        $trimmed = preg_replace('/^[\s\x{00A0}\x{FEFF}]+|[\s\x{00A0}\x{FEFF}]+$/u', '', $text);
        return $trimmed ?? trim($text);
    }

    private static function failed(array $errors, string $opfPath = ''): array
    {
        return [
            'isReadable' => false,
            'metadata' => [
                'title' => null, 'authors' => [], 'language' => null, 'identifier' => null, 'identifiers' => [],
                'isbn' => null, 'description' => null, 'publisher' => null, 'publishedDate' => null,
            ],
            'technical' => [
                'epubVersion' => null, 'opfPath' => $opfPath, 'navPath' => null, 'ncxPath' => null, 'coverHref' => null,
                'packageIdentifier' => null, 'hasNav' => false, 'hasNcx' => false, 'manifestItemCount' => 0,
                'spineItemCount' => 0, 'warnings' => [], 'errors' => $errors,
            ],
            'coverPath' => null,
        ];
    }

    private static function findRootfilePath(string $containerXml): ?string
    {
        preg_match_all('/<rootfile\b([^>]*)>/i', $containerXml, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $path = self::attr($match[1], 'full-path');
            if ($path !== null) {
                return $path;
            }
        }
        return null;
    }

    /** @return list<array{id: string, href: string, resolvedHref: string, mediaType: ?string, properties: string}> */
    private static function parseManifestItems(string $opfXml, string $opfPath): array
    {
        preg_match_all('/<item\b([^>]*)\/?>/i', $opfXml, $matches, PREG_SET_ORDER);
        $items = [];
        foreach ($matches as $match) {
            $id = self::attr($match[1], 'id');
            $href = self::attr($match[1], 'href');
            if ($id === null || $href === null) {
                continue;
            }
            $items[] = [
                'id' => $id,
                'href' => $href,
                'resolvedHref' => self::resolveRelative($opfPath, $href),
                'mediaType' => self::attr($match[1], 'media-type'),
                'properties' => (string) self::attr($match[1], 'properties'),
            ];
        }
        return $items;
    }

    /** @return list<string> */
    private static function parseSpineIds(string $opfXml): array
    {
        preg_match_all('/<itemref\b([^>]*)\/?>/i', $opfXml, $matches, PREG_SET_ORDER);
        $ids = [];
        foreach ($matches as $match) {
            $idref = self::attr($match[1], 'idref');
            if ($idref !== null) {
                $ids[] = $idref;
            }
        }
        return $ids;
    }

    /**
     * @param list<array{id: string, href: string, resolvedHref: string, mediaType: ?string, properties: string}> $manifest
     * @return array{id: string, href: string, resolvedHref: string, mediaType: ?string, properties: string}|null
     */
    private static function findCoverItem(string $opfXml, array $manifest, string $opfPath, EpubArchive $archive): ?array
    {
        foreach ($manifest as $item) {
            if (self::containsToken($item['properties'], 'cover-image')) {
                return $item;
            }
        }

        preg_match_all('/<meta\b([^>]*)\/?>/i', $opfXml, $metas, PREG_SET_ORDER);
        $legacyCoverId = null;
        foreach ($metas as $meta) {
            if (strcasecmp((string) self::attr($meta[1], 'name'), 'cover') === 0) {
                $legacyCoverId = self::attr($meta[1], 'content');
                break;
            }
        }
        if ($legacyCoverId !== null) {
            foreach ($manifest as $item) {
                if ($item['id'] === $legacyCoverId) {
                    return $item;
                }
            }
        }

        $guide = self::findGuideCoverItem($opfXml, $manifest, $opfPath, $archive);
        if ($guide !== null) {
            return $guide;
        }

        foreach ($manifest as $item) {
            if (str_starts_with((string) $item['mediaType'], 'image/') && stripos($item['href'], 'cover') !== false) {
                return $item;
            }
        }

        foreach ($archive->listEntries() as $entry) {
            $fileName = basename(str_replace('\\', '/', $entry));
            $dot = strrpos($fileName, '.');
            $stem = $dot === false ? $fileName : substr($fileName, 0, $dot);
            $extension = $dot === false ? '' : strtolower(substr($fileName, $dot + 1));
            if (strcasecmp($stem, 'cover') === 0 && in_array($extension, self::COVER_IMAGE_EXTENSIONS, true)) {
                return [
                    'id' => 'foliore-undeclared-cover',
                    'href' => $entry,
                    'resolvedHref' => $entry,
                    'mediaType' => self::coverMediaType($extension),
                    'properties' => '',
                ];
            }
        }
        return null;
    }

    /**
     * @param list<array{id: string, href: string, resolvedHref: string, mediaType: ?string, properties: string}> $manifest
     * @return array{id: string, href: string, resolvedHref: string, mediaType: ?string, properties: string}|null
     */
    private static function findGuideCoverItem(string $opfXml, array $manifest, string $opfPath, EpubArchive $archive): ?array
    {
        preg_match_all('/<reference\b([^>]*)\/?>/i', $opfXml, $references, PREG_SET_ORDER);
        $guideHref = null;
        foreach ($references as $reference) {
            if (strcasecmp((string) self::attr($reference[1], 'type'), 'cover') === 0) {
                $guideHref = self::attr($reference[1], 'href');
                break;
            }
        }
        if ($guideHref === null) {
            return null;
        }
        $guidePath = self::resolveRelative($opfPath, $guideHref);
        foreach ($manifest as $item) {
            if ($item['resolvedHref'] === $guidePath && str_starts_with((string) $item['mediaType'], 'image/')) {
                return $item;
            }
        }
        $document = $archive->readText($guidePath);
        if ($document === null) {
            return null;
        }
        preg_match_all('/<(?:img|image)\b([^>]*)\/?>/i', self::utf8($document), $images, PREG_SET_ORDER);
        $imageHref = null;
        foreach ($images as $image) {
            $imageHref = self::attr($image[1], 'src') ?? self::attr($image[1], 'xlink:href') ?? self::attr($image[1], 'href');
            if ($imageHref !== null) {
                break;
            }
        }
        if ($imageHref === null) {
            return null;
        }
        $imagePath = self::resolveRelative($guidePath, $imageHref);
        foreach ($manifest as $item) {
            if ($item['resolvedHref'] === $imagePath && str_starts_with((string) $item['mediaType'], 'image/')) {
                return $item;
            }
        }
        return null;
    }

    private static function firstTagAttributes(string $xml, string $localName): ?string
    {
        return preg_match('/<' . self::NS . $localName . '\b([^>]*)>/i', $xml, $match) === 1 ? $match[1] : null;
    }

    private static function tagText(string $xml, string $localName): ?string
    {
        return self::tagTexts($xml, $localName)[0] ?? null;
    }

    /** @return list<string> */
    private static function tagTexts(string $xml, string $localName): array
    {
        $pattern = '/<' . self::NS . $localName . '\b[^>]*>(.*?)<\/' . self::NS . $localName . '>/is';
        if (preg_match_all($pattern, $xml, $matches) === false) {
            return [];
        }
        $values = [];
        foreach ($matches[1] as $raw) {
            $value = self::cleanXmlText($raw);
            if (trim($value) !== '' && !in_array($value, $values, true)) {
                $values[] = $value;
            }
        }
        return $values;
    }

    /** @return array<string, string> */
    private static function parseIdentifiers(string $xml): array
    {
        $pattern = '/<' . self::NS . 'identifier\b([^>]*)>(.*?)<\/' . self::NS . 'identifier>/is';
        if (preg_match_all($pattern, $xml, $matches, PREG_SET_ORDER) === false) {
            return [];
        }
        $identifiers = [];
        foreach ($matches as $match) {
            $value = self::cleanXmlText($match[2]);
            if (trim($value) === '') {
                continue;
            }
            $scheme = self::attr($match[1], 'opf:scheme') ?? self::attr($match[1], 'scheme');
            $id = self::attr($match[1], 'id');
            $baseKey = match (true) {
                self::extractIsbn($value) !== null => 'isbn',
                $scheme !== null => self::identifierKey($scheme),
                $id !== null => self::identifierKey($id),
                default => 'identifier',
            };
            $key = $baseKey;
            if (array_key_exists($key, $identifiers)) {
                $index = 2;
                while (array_key_exists($baseKey . $index, $identifiers)) {
                    $index++;
                }
                $key = $baseKey . $index;
            }
            $identifiers[$key] = $value;
        }
        return $identifiers;
    }

    private static function publicationDate(string $opfXml): ?string
    {
        $candidates = array_merge(self::dateTagCandidates($opfXml), self::metaDateCandidates($opfXml));
        foreach (['publication', 'neutral'] as $kind) {
            foreach ($candidates as $candidate) {
                if ($candidate['kind'] === $kind) {
                    $date = self::publicationDateOrNull($candidate['value']);
                    if ($date !== null) {
                        return $date;
                    }
                }
            }
        }
        return null;
    }

    /** @return list<array{value: string, kind: string}> */
    private static function dateTagCandidates(string $xml): array
    {
        $pattern = '/<' . self::NS . 'date\b([^>]*)>(.*?)<\/' . self::NS . 'date>/is';
        if (preg_match_all($pattern, $xml, $matches, PREG_SET_ORDER) === false) {
            return [];
        }
        $candidates = [];
        foreach ($matches as $match) {
            $value = self::cleanXmlText($match[2]);
            $kind = self::classifyDate($match[1]);
            if (trim($value) !== '' && $kind !== 'modification') {
                $candidates[] = ['value' => $value, 'kind' => $kind];
            }
        }
        return $candidates;
    }

    /** @return list<array{value: string, kind: string}> */
    private static function metaDateCandidates(string $xml): array
    {
        if (preg_match_all('/<meta\b([^>]*)>(.*?)<\/meta>|<meta\b([^>]*)\/>/is', $xml, $matches, PREG_SET_ORDER) === false) {
            return [];
        }
        $candidates = [];
        foreach ($matches as $match) {
            $attrs = trim($match[1] ?? '') === '' ? ($match[3] ?? '') : $match[1];
            $marker = self::attr($attrs, 'property') ?? self::attr($attrs, 'name');
            if ($marker === null) {
                continue;
            }
            $markerKey = strtolower($marker);
            if (!str_contains($markerKey, 'date') && !str_contains($markerKey, 'issued') && !str_contains($markerKey, 'modified') && !str_contains($markerKey, 'timestamp')) {
                continue;
            }
            $inner = $match[2] ?? '';
            $value = self::cleanXmlText(trim($inner) === '' ? (string) self::attr($attrs, 'content') : $inner);
            $kind = self::classifyDate($attrs);
            if (trim($value) !== '' && $kind !== 'modification') {
                $candidates[] = ['value' => $value, 'kind' => $kind];
            }
        }
        return $candidates;
    }

    private static function classifyDate(string $attrs): string
    {
        $marker = strtolower(implode(' ', array_filter([
            self::attr($attrs, 'opf:event'),
            self::attr($attrs, 'event'),
            self::attr($attrs, 'property'),
            self::attr($attrs, 'name'),
        ], static fn (?string $value): bool => $value !== null)));
        if (str_contains($marker, 'modification') || str_contains($marker, 'modified') || str_contains($marker, 'timestamp')) {
            return 'modification';
        }
        if (str_contains($marker, 'publication') || str_contains($marker, 'published') || str_contains($marker, 'issued')) {
            return 'publication';
        }
        return 'neutral';
    }

    private static function containsToken(string $value, string $token): bool
    {
        foreach (preg_split('/\s+/', $value) ?: [] as $part) {
            if (strcasecmp($part, $token) === 0) {
                return true;
            }
        }
        return false;
    }

    private static function identifierKey(string $value): string
    {
        $key = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($value)), '_');
        return $key === '' ? 'identifier' : $key;
    }

    private static function coverMediaType(string $extension): string
    {
        return match ($extension) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'avif' => 'image/avif',
            'heif', 'heic' => 'image/heif',
            default => 'application/octet-stream',
        };
    }

    private static function isValidIsbn13(string $value): bool
    {
        if (strlen($value) !== 13 || !ctype_digit($value)) {
            return false;
        }
        $sum = 0;
        for ($index = 0; $index < 12; $index++) {
            $sum += (int) $value[$index] * ($index % 2 === 0 ? 1 : 3);
        }
        return (10 - ($sum % 10)) % 10 === (int) $value[12];
    }

    private static function isValidIsbn10(string $value): bool
    {
        if (strlen($value) !== 10) {
            return false;
        }
        $sum = 0;
        for ($index = 0; $index < 10; $index++) {
            $char = $value[$index];
            if ($index === 9 && $char === 'X') {
                $digit = 10;
            } elseif (ctype_digit($char)) {
                $digit = (int) $char;
            } else {
                return false;
            }
            $sum += $digit * (10 - $index);
        }
        return $sum % 11 === 0;
    }

    /** Converts an XML document to UTF-8 when its declaration names another encoding. */
    private static function xmlToUtf8(string $xml): string
    {
        if (preg_match('/^\s*<\?xml[^>]*\bencoding\s*=\s*["\']([A-Za-z0-9._-]+)["\']/', $xml, $match) === 1) {
            $encoding = strtoupper($match[1]);
            if (!in_array($encoding, ['UTF-8', 'UTF8', 'US-ASCII', 'ASCII'], true) && in_array($encoding, array_map('strtoupper', mb_list_encodings()), true)) {
                $converted = @mb_convert_encoding($xml, 'UTF-8', $encoding);
                if (is_string($converted)) {
                    return $converted;
                }
            }
        }
        return self::utf8($xml);
    }

    private static function utf8(string $text): string
    {
        return mb_check_encoding($text, 'UTF-8') ? $text : mb_scrub($text, 'UTF-8');
    }
}

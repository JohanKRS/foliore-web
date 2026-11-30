<?php

declare(strict_types=1);

namespace Foliore\Metadata;

/**
 * Reading catalog records (MetadataJson.kt and the helpers next to it in the
 * app): JSON fields as text, catalog markup as plain text, author names in
 * reading order and the comparison form of titles.
 */
final class Text
{
    // Hosts without intl fold accents with this table (Latin letters, from Unicode's decompositions).
    private const ACCENTED = 'ÀÁÂÃÄÅÇÈÉÊËÌÍÎÏÑÒÓÔÕÖÙÚÛÜÝàáâãäåçèéêëìíîïñòóôõöùúûüýÿĀāĂăĄąĆćĈĉĊċČčĎďĒēĔĕĖėĘęĚěĜĝĞğĠġĢģĤĥĨĩĪīĬĭĮįİĴĵĶķĹĺĻļĽľŃńŅņŇňŌōŎŏŐőŔŕŖŗŘřŚśŜŝŞşŠšŢţŤťŨũŪūŬŭŮůŰűŲųŴŵŶŷŸŹźŻżŽžƠơƯưǍǎǏǐǑǒǓǔǕǖǗǘǙǚǛǜǞǟǠǡǢǣǦǧǨǩǪǫǬǭǮǯǰǴǵǸǹǺǻǼǽǾǿȀȁȂȃȄȅȆȇȈȉȊȋȌȍȎȏȐȑȒȓȔȕȖȗȘșȚțȞȟȦȧȨȩȪȫȬȭȮȯȰȱȲȳḀḁḂḃḄḅḆḇḈḉḊḋḌḍḎḏḐḑḒḓḔḕḖḗḘḙḚḛḜḝḞḟḠḡḢḣḤḥḦḧḨḩḪḫḬḭḮḯḰḱḲḳḴḵḶḷḸḹḺḻḼḽḾḿṀṁṂṃṄṅṆṇṈṉṊṋṌṍṎṏṐṑṒṓṔṕṖṗṘṙṚṛṜṝṞṟṠṡṢṣṤṥṦṧṨṩṪṫṬṭṮṯṰṱṲṳṴṵṶṷṸṹṺṻṼṽṾṿẀẁẂẃẄẅẆẇẈẉẊẋẌẍẎẏẐẑẒẓẔẕẖẗẘẙẛẠạẢảẤấẦầẨẩẪẫẬậẮắẰằẲẳẴẵẶặẸẹẺẻẼẽẾếỀềỂểỄễỆệỈỉỊịỌọỎỏỐốỒồỔổỖỗỘộỚớỜờỞởỠỡỢợỤụỦủỨứỪừỬửỮữỰựỲỳỴỵỶỷỸỹ';
    private const PLAIN = 'AAAAAACEEEEIIIINOOOOOUUUUYaaaaaaceeeeiiiinooooouuuuyyAaAaAaCcCcCcCcDdEeEeEeEeEeGgGgGgGgHhIiIiIiIiIJjKkLlLlLlNnNnNnOoOoOoRrRrRrSsSsSsSsTtTtUuUuUuUuUuUuWwYyYZzZzZzOoUuAaIiOoUuUuUuUuUuAaAaÆæGgKkOoOoƷʒjGgNnAaÆæØøAaAaEeEeIiIiOoOoRrRrUuUuSsTtHhAaEeOoOoOoOoYyAaBbBbBbCcDdDdDdDdDdEeEeEeEeEeFfGgHhHhHhHhHhIiIiKkKkKkLlLlLlLlMmMmMmNnNnNnNnOoOoOoOoPpPpRrRrRrRrSsSsSsSsSsTtTtTtTtUuUuUuUuUuVvVvWwWwWwWwWwXxXxYyZzZzZzhtwyſAaAaAaAaAaAaAaAaAaAaAaAaEeEeEeEeEeEeEeEeIiIiOoOoOoOoOoOoOoOoOoOoOoOoUuUuUuUuUuUuUuYyYyYyYy';

    /** @var array<string, string>|null */
    private static ?array $fold = null;

    /** Lower case without accents, as MetadataSearchRules.normalize starts. */
    public static function fold(string $value): string
    {
        if (class_exists(\Normalizer::class)) {
            $value = (string) \Normalizer::normalize($value, \Normalizer::FORM_D);
        } else {
            self::$fold ??= array_combine(mb_str_split(self::ACCENTED), mb_str_split(self::PLAIN));
            $value = strtr($value, self::$fold);
        }
        return mb_strtolower((string) preg_replace('/\p{M}+/u', '', $value), 'UTF-8');
    }

    /** MetadataSearchRules.normalize: words only, folded, single spaces. */
    public static function normalize(string $value): string
    {
        $value = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', self::fold($value));
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    /** JsonObject.text: a scalar field as trimmed text, or null. */
    public static function text(array $object, string $key): ?string
    {
        $value = $object[$key] ?? null;
        if (is_bool($value)) {
            $value = $value ? 'true' : 'false';
        } elseif (is_float($value)) {
            $value = self::number($value);
        }
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $text = trim((string) $value);
        return $text === '' ? null : $text;
    }

    /** JsonObject.obj */
    public static function obj(array $object, string $key): ?array
    {
        $value = $object[$key] ?? null;
        return is_array($value) && ($value === [] || !array_is_list($value)) ? $value : null;
    }

    /** JsonObject.items: the elements of a list field. @return list<mixed> */
    public static function items(array $object, string $key): array
    {
        $value = $object[$key] ?? null;
        return is_array($value) && array_is_list($value) ? $value : [];
    }

    /** The objects of a list field. @return list<array<string, mixed>> */
    public static function objects(array $object, string $key): array
    {
        return array_values(array_filter(
            self::items($object, $key),
            static fn (mixed $item): bool => is_array($item) && ($item === [] || !array_is_list($item)),
        ));
    }

    /** JsonObject.strings: the scalar elements of a list field as text. @return list<string> */
    public static function strings(array $object, string $key): array
    {
        $strings = [];
        foreach (self::items($object, $key) as $item) {
            $text = self::text(['v' => $item], 'v');
            if ($text !== null) {
                $strings[] = $text;
            }
        }
        return $strings;
    }

    /** JsonObject.values: a field that is a list in some records and a single value in others. @return list<string> */
    public static function values(array $object, string $key): array
    {
        $strings = self::strings($object, $key);
        if ($strings !== []) {
            return $strings;
        }
        $text = self::text($object, $key);
        return $text === null ? [] : [$text];
    }

    /** A description field, plain or {"value": …}, as readable text. */
    public static function description(array $object): ?string
    {
        $nested = self::obj($object, 'description');
        $text = self::text($object, 'description') ?? ($nested === null ? null : self::text($nested, 'value'));
        if ($text === null) {
            return null;
        }
        $text = self::display($text);
        return $text === '' ? null : $text;
    }

    /**
     * String.displayMetadataText: HTML and Markdown from catalogs as plain
     * text, without links that only promote downloads.
     */
    public static function display(string $value): string
    {
        if (str_contains($value, '<') || str_contains($value, '&')) {
            $value = (string) preg_replace('~<\s*(br|/p|/div|/li)\b[^>]*>~i', "\n", $value);
            $value = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $value = (string) preg_replace_callback('~\[([^\]]+)\]\((?:https?://|//)[^)]+\)~u', static function (array $match): string {
            $label = trim($match[1], '*_ ');
            return preg_match('/^(pdf|epub|download|read online|baixar)$/i', $label) === 1 ? '' : $label;
        }, $value);
        $value = (string) preg_replace('/(?<!\w)[*_]{1,2}([^*_\n]+)[*_]{1,2}(?!\w)/u', '$1', $value);
        $value = str_replace("\u{00a0}", ' ', $value);
        $lines = array_map('trim', preg_split('/\r\n|\r|\n/', $value) ?: []);
        return trim((string) preg_replace('/\n{3,}/', "\n\n", implode("\n", $lines)));
    }

    /** String.catalogAuthor: "Liu, Cixin, author" or "Herbert, Frank (1920-1986)" as "Cixin Liu", "Frank Herbert". */
    public static function catalogAuthor(string $value): string
    {
        $clean = (string) preg_replace('/\s*\([^)]*\d[^)]*\)/u', '', $value);
        $clean = (string) preg_replace('/,?\s*\d{3,4}\s*[-–].*$/u', '', $clean);
        $clean = rtrim(trim((string) preg_replace('/,?\s*(author|auteur|illustrator|editor|traducteur)\.?$/iu', '', $clean)), ',');
        $parts = array_map('trim', explode(',', $clean, 2));
        return count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '' ? $parts[1] . ' ' . $parts[0] : $clean;
    }

    /** String.sortAuthor: "Cixin Liu" as "Liu, Cixin". */
    public static function sortAuthor(string $value): string
    {
        $words = preg_split('/\s+/u', trim(self::catalogAuthor($value))) ?: [];
        if (count($words) < 2) {
            return $value;
        }
        $last = array_pop($words);
        return $last . ', ' . implode(' ', $words);
    }

    /** The surname, which catalogs match best. */
    public static function authorSearchName(string $value): string
    {
        $name = self::catalogAuthor($value);
        $space = strrpos($name, ' ');
        return trim($space === false ? $name : substr($name, $space + 1));
    }

    /** Text safe inside a quoted catalog query. */
    public static function searchPhrase(string $value): string
    {
        return trim((string) preg_replace('/[\\\\"()]/u', ' ', $value));
    }

    /** Some imported catalog titles start with the author's byline; drop it only for a known author. @param list<string> $authors */
    public static function withoutAuthorByline(string $title, array $authors): string
    {
        foreach ($authors as $author) {
            if (trim($author) === '') {
                continue;
            }
            if (preg_match('/^by\s+' . preg_quote($author, '/') . '\s+/iu', trim($title), $match) === 1) {
                $rest = substr(trim($title), strlen($match[0]));
                return $rest === '' ? $title : $rest;
            }
        }
        return $title;
    }

    public static function workKey(?string $value): ?string
    {
        return $value !== null && preg_match('~^/works/OL[0-9]+W$~', $value) === 1 ? $value : null;
    }

    public static function editionKey(?string $value): ?string
    {
        return $value !== null && preg_match('~^/books/OL[0-9]+M$~', $value) === 1 ? $value : null;
    }

    public static function authorKey(?string $value): ?string
    {
        return $value !== null && preg_match('~^/authors/OL[0-9]+A$~', $value) === 1 ? $value : null;
    }

    /** A number as Kotlin prints a Double's JSON content: 1.0 as "1.0", 0.5 as "0.5". */
    private static function number(float $value): string
    {
        $text = rtrim(rtrim(sprintf('%.15F', $value), '0'), '.');
        return str_contains($text, '.') ? $text : $text . '.0';
    }
}

<?php

declare(strict_types=1);

namespace Foliore\Ai;

use Foliore\Library\Books;
use Foliore\Metadata\Languages;
use Foliore\Metadata\Text;

/**
 * One metadata standard for every book the AI fills in (MetadataStandard in
 * the app): the language as a BCP 47 code, shown by its full name, and tags
 * taken from the Thema subject categories by their readable names. Every
 * field is rewritten to it, also the ones that already had a value, so the
 * books of a series end up alike.
 */
final class MetadataStandard
{
    /** 1 to 3 genres plus at most 3 subjects. */
    public const MAX_TAGS = 6;
    /** The library's tags sent with a request, most used first. */
    public const MAX_LIBRARY_TAGS = 200;

    /** The same editorial brief reaches the editor, the library conversation and MCP's metadata_standard. */
    public const ABOUT_INSTRUCTIONS = <<<'TEXT'
        When writing description/about, write original jacket copy in the requested language. Give it the warmth and judgement of an editor who knows this particular book. Let its humour, unease, tenderness or sense of scale come through in the telling. A passage from the middle is for tone and cadence alone. Never tell, quote or hint at its events or imitate the author's prose.
        For fiction, open with a moment, a peculiar rule, an object out of place or a precise fact that could only introduce this work. Show who it matters to, what they want and the complication that follows. Use a telling everyday detail to give even the largest stakes a human scale. Vary the rhythm. A short sentence can change the meaning of the one before it.
        For nonfiction, start with a real incident, discovery or puzzle and follow the author's argument through specific people or examples. Attribute claims and predictions. For a collection, bring a few distinct premises into conversation around a shared idea.
        Leave the reader with a live tension, an irony or a fresh echo of the opening. When it adds something, a brief editorial last line can place the book in its series, capture its particular appeal or mention a verified distinction. Vary the ending. Cut any sentence that could sell a dozen other books.
        Usually three paragraphs of unequal length, sometimes two or four. In English aim for roughly 130–190 words, with comparable depth in other languages. Follow the natural rhythm of the language and the reader's chosen examples. Never pad.
        Stay spoiler-free. Use only verified details of the opening premise. Protect twists, outcomes, deaths, hidden identities and the endings of earlier volumes. Never invent scenes, dialogue, motives, awards, sales or praise. Use sources for facts alone and never copy or paraphrase blurbs or reviews. If reliable material is too thin, preserve the existing About. Return null only if it is missing.
        Write it as simple HTML with each paragraph in its own <p>. Use <em> for titles of works, foreign words or occasional emphasis and <strong> very sparingly. No other tags, attributes, links, headings or lists.
        TEXT;

    /**
     * Rules for the model. $textLanguage is the language for tags and the
     * About text, or null for each book's own language; $libraryTags are
     * reused when they name the same category. Without $rewrite (the
     * conversation about the library, which changes only what it is asked
     * to), the fields that are not touched stay as they are.
     *
     * @param list<string> $libraryTags
     */
    public static function instructions(?string $textLanguage, array $libraryTags, bool $rewrite = true): string
    {
        $lines = $rewrite ? [
            'Rewrite every field to this standard, also the ones that already have a value: the current values are only clues, and the person wants every book, and every book of a series, filled in the same way.',
        ] : ['Every value you write follows this standard:'];
        array_push($lines,
            'title is the book\'s own published title in the edition\'s language, without the series name, the volume number, the author, file-name residue or edition notes, unless they are part of the published title. Use the publisher\'s capitalization for that language. subtitle is only a published subtitle, never the series.',
            'authors are full names as the books credit them, one person per item, the same spelling in every book by them. sortAuthor is the first author as "Surname, Given names".',
            'seriesName is the series as its publisher names it, written identically for every book of the series; seriesIndex is the book\'s number in it.',
            'publisher is the imprint\'s usual name, without "Ltda", "Inc." or similar suffixes.',
            'publishedDate is the year the work was first published, in its original language: never the year of this edition, a reprint, a translation or the ebook, even when the other fields describe this edition. A classic or a translated book has the year it first came out (Dom Casmurro is 1899). Only the four-digit year, or null when it cannot be verified.',
            'language must be a BCP 47 tag as EPUB dc:language stores it, such as "en", "pt-BR" or "fr". Keep the current language when it is right for the book. When it is missing, or written as a name such as "English" or "Português", return the tag instead.',
        );
        if ($textLanguage === null) {
            $lines[] = 'Write description/about and tags in the book\'s own language, given by the language field. If the language is unknown, infer it from the title and the existing text first.';
        } else {
            $name = class_exists(\Locale::class) ? (string) \Locale::getDisplayName($textLanguage, 'en') : $textLanguage;
            $lines[] = "Write description/about and tags in $name ($textLanguage), even when the book is in another language. The language field still names the book's own language.";
        }
        $lines[] = self::ABOUT_INSTRUCTIONS;
        $lines[] = 'Tags follow the Thema subject categories, the international standard of the book trade, written as their readable category names and never as Thema codes. Return 1 to 3 genre tags first, at the most specific level that is still useful (for example "Science fiction", then "Hard science fiction"), then at most 3 subject tags, only for topics central to the book (for example "Space exploration"). Use sentence case, like a catalog heading. Never tag the format, the author, the title, the series, a year, or catch-alls such as "Fiction", "Novel", "Book" or "eBook".';
        if ($libraryTags !== []) {
            $lines[] = 'Tags already used in this library: ' . implode(', ', $libraryTags) . '. When one of them names the same category in the language required above, return it exactly as written instead of a new variant.';
        }
        return implode("\n", $lines);
    }

    /**
     * Applies the standard in code too, whatever the model returned: the
     * language as a code, and at most six tags without repeats, in the
     * library's spelling when it has the same tag.
     *
     * @param list<string> $libraryTags
     */
    public static function standardize(array $preview, array $libraryTags): array
    {
        $known = [];
        foreach ($libraryTags as $tag) {
            $known[self::tagKey($tag)] ??= $tag;
        }
        $tags = [];
        foreach ($preview['tags'] ?? [] as $tag) {
            $tag = rtrim(trim((string) $tag), '.');
            $tag = trim($tag);
            if ($tag === '') {
                continue;
            }
            $key = self::tagKey($tag);
            $tags[$key] ??= $known[$key] ?? mb_strtoupper(mb_substr($tag, 0, 1)) . mb_substr($tag, 1);
        }
        $language = $preview['language'] ?? null;
        if (is_string($language) && trim($language) !== '') {
            $language = Languages::code($language) ?? trim($language);
        }
        return ['tags' => array_slice(array_values($tags), 0, self::MAX_TAGS), 'language' => $language] + $preview;
    }

    /**
     * The library's tags, most used first (alphabetical on a tie), one
     * spelling per tag, as the app sends them.
     *
     * @return list<string>
     */
    public static function libraryTags(Books $books): array
    {
        $counts = [];
        $spelling = [];
        foreach ($books->libraryTagLists() as $tags) {
            $seen = [];
            foreach ($tags as $tag) {
                $tag = trim((string) $tag);
                $key = self::tagKey($tag);
                if ($tag === '' || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $spelling[$key] ??= $tag;
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }
        $keys = array_keys($counts);
        usort($keys, static fn (string $a, string $b): int => ($counts[$b] <=> $counts[$a]) ?: strcmp($a, $b));
        return array_map(static fn (string $key): string => $spelling[$key], array_slice($keys, 0, self::MAX_LIBRARY_TAGS));
    }

    /** Case and accents don't make a different tag: "Ficção científica" = "ficcao cientifica". */
    private static function tagKey(string $tag): string
    {
        return (string) preg_replace('/\s+/u', ' ', Text::fold(trim($tag)));
    }
}

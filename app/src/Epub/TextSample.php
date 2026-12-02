<?php

declare(strict_types=1);

namespace Foliore\Epub;

/**
 * A passage of the book's own text, for the AI to hear the author's voice
 * when it writes the About text. It comes from the middle of the book: the
 * first pages are often a foreword, or an introduction by someone else.
 */
final class TextSample
{
    public const MAX_CHARS = 2500;
    /** Less text than this is no sample of a voice (a picture book, a book of tables). */
    private const MIN_CHARS = 400;
    /** Documents read after the middle one, looking for enough prose. */
    private const MAX_DOCUMENTS = 6;

    /** Whole paragraphs from the middle of the book, or null when it has too little text. */
    public static function middle(EpubArchive $archive, int $maxChars = self::MAX_CHARS): ?string
    {
        $paths = EpubParser::spinePaths($archive);
        $sizes = array_map(static fn (string $path): int => max(0, (int) $archive->size($path)), $paths);
        $total = array_sum($sizes);
        if ($total === 0) {
            return null;
        }
        // The document holding the book's middle byte, and how far into it that byte is.
        $start = 0;
        $within = 0.0;
        $before = 0;
        foreach ($sizes as $index => $size) {
            if ($before + $size >= $total / 2) {
                $start = $index;
                $within = $size > 0 ? ($total / 2 - $before) / $size : 0.0;
                break;
            }
            $before += $size;
        }
        $sample = [];
        $length = 0;
        for ($index = $start; $index < count($paths) && $index < $start + self::MAX_DOCUMENTS && $length < $maxChars; $index++) {
            $html = $archive->readText($paths[$index]);
            $paragraphs = $html === null ? [] : self::paragraphs($html);
            if ($index === $start) {
                $paragraphs = array_slice($paragraphs, (int) floor(count($paragraphs) * $within));
            }
            foreach ($paragraphs as $paragraph) {
                if ($length + mb_strlen($paragraph) > $maxChars) {
                    if ($sample === []) {
                        $sample[] = self::cut($paragraph, $maxChars);
                    }
                    $length = $maxChars;
                    break;
                }
                $sample[] = $paragraph;
                $length += mb_strlen($paragraph) + 2;
            }
        }
        $text = implode("\n\n", $sample);
        return mb_strlen($text) >= self::MIN_CHARS ? $text : null;
    }

    /**
     * The text of each paragraph of an XHTML document, in order.
     *
     * @return list<string>
     */
    public static function paragraphs(string $html): array
    {
        $html = mb_check_encoding($html, 'UTF-8') ? $html : mb_scrub($html, 'UTF-8');
        if (preg_match('/<body\b[^>]*>(.*)<\/body>/is', $html, $match) === 1) {
            $html = $match[1];
        }
        $html = (string) preg_replace('/<(script|style|head|svg|math)\b.*?<\/\1>/is', ' ', $html);
        // Every block ends a paragraph; inline tags only join words.
        $html = (string) preg_replace('/<\/?(p|div|h[1-6]|li|blockquote|section|article|br|tr|dd|dt)\b[^>]*>/i', "\n", $html);
        $text = html_entity_decode((string) preg_replace('/<[^>]+>/', '', $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $paragraphs = [];
        foreach (explode("\n", $text) as $line) {
            $line = trim((string) preg_replace('/[\s\x{00A0}\x{FEFF}]+/u', ' ', $line));
            if ($line !== '') {
                $paragraphs[] = $line;
            }
        }
        return $paragraphs;
    }

    /** A paragraph longer than the sample, cut at a word. */
    private static function cut(string $paragraph, int $maxChars): string
    {
        $cut = mb_substr($paragraph, 0, $maxChars);
        $space = mb_strrpos($cut, ' ');
        return ($space !== false && $space > $maxChars / 2 ? mb_substr($cut, 0, $space) : $cut) . '…';
    }
}

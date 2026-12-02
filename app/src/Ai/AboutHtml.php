<?php

declare(strict_types=1);

namespace Foliore\Ai;

/**
 * The About text as the AI writes it: simple HTML, which the EPUB's
 * dc:description holds and reading apps show. Only paragraphs, line breaks,
 * italics and bold are kept, without attributes; any other tag gives way to
 * its text, and scripts and styles go entirely. Plain text stays as it is.
 */
final class AboutHtml
{
    /** The tags kept, as written. */
    public const TAGS = ['p', 'br', 'em', 'i', 'strong', 'b'];
    private const DROPPED = ['script', 'style', 'template', 'head', 'title', 'iframe', 'object', 'noscript'];
    private const BLOCKS = ['div', 'section', 'article', 'blockquote', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'pre', 'table', 'tr'];

    public static function clean(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        $text = trim($text);
        if ($text === '' || preg_match('/<[a-zA-Z\/!]|&[a-zA-Z#][a-zA-Z0-9]*;/', $text) !== 1) {
            return $text === '' ? null : $text;
        }
        $document = new \DOMDocument();
        $errors = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $text . '</body></html>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($errors);
        $body = $loaded ? $document->getElementsByTagName('body')->item(0) : null;
        if ($body === null) {
            return trim(strip_tags($text));
        }
        $html = self::children($body);
        // No empty paragraphs, and no space at their edges.
        $html = (string) preg_replace(['/<p>\s*(?:<br>\s*)*<\/p>/', '/<p>\s+/', '/\s+<\/p>/', '/\s*(<br>)\s*/'], ['', '<p>', '</p>', '$1'], $html);
        $html = trim((string) preg_replace('/[ \t\r\n]+/', ' ', $html));
        return $html === '' ? null : $html;
    }

    private static function holdsBlocks(\DOMElement $element): bool
    {
        foreach ($element->getElementsByTagName('*') as $inner) {
            $name = strtolower($inner->tagName);
            if ($name === 'p' || in_array($name, self::BLOCKS, true)) {
                return true;
            }
        }
        return false;
    }

    private static function children(\DOMNode $node): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $out .= htmlspecialchars($child->data, ENT_NOQUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
            } elseif ($child instanceof \DOMElement) {
                $name = strtolower($child->tagName);
                if (in_array($name, self::DROPPED, true)) {
                    continue;
                }
                if ($name === 'br') {
                    $out .= '<br>';
                } elseif (in_array($name, self::TAGS, true)) {
                    $out .= '<' . $name . '>' . self::children($child) . '</' . $name . '>';
                } elseif (in_array($name, self::BLOCKS, true)) {
                    // Another block becomes a paragraph of its own, or gives way to the blocks inside it.
                    $out .= self::holdsBlocks($child) ? self::children($child) : '<p>' . self::children($child) . '</p>';
                } else {
                    $out .= self::children($child);
                }
            }
        }
        return $out;
    }
}

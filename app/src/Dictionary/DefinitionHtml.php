<?php

declare(strict_types=1);

namespace Foliore\Dictionary;

/**
 * A definition as the reader shows it. The dictionaries' HTML comes from
 * Wiktionary: only the tags of text, lists and tables are kept, without
 * their attributes, except a link to another word (bword://), which becomes
 * <a data-word>, and the class of a pronunciation (ipa). Pictures, styles,
 * scripts and links out go. Plain text definitions (type m) are escaped.
 */
final class DefinitionHtml
{
    private const KEPT = ['p', 'br', 'b', 'strong', 'i', 'em', 'u', 'sub', 'sup', 'small', 'ol', 'ul', 'li', 'dl', 'dt', 'dd', 'h4', 'h5',
        'blockquote', 'table', 'thead', 'tbody', 'tr', 'td', 'th', 'div'];
    private const RENAMED = ['h1' => 'h4', 'h2' => 'h4', 'h3' => 'h4', 'h6' => 'h5', 'section' => 'div', 'article' => 'div', 'caption' => 'p'];
    private const DROPPED = ['script', 'style', 'template', 'head', 'title', 'iframe', 'object', 'embed', 'noscript', 'img', 'picture', 'svg',
        'math', 'audio', 'video', 'source', 'link', 'meta', 'form', 'input', 'button', 'select', 'textarea'];
    private const VOID = ['br'];

    public static function clean(string $definition, string $type = 'h'): string
    {
        if ($type === 'm' || $type === '') {
            return nl2br(htmlspecialchars(trim($definition), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'), false);
        }
        $document = new \DOMDocument();
        $errors = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $definition . '</body></html>', LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($errors);
        $body = $loaded ? $document->getElementsByTagName('body')->item(0) : null;
        if ($body === null) {
            return htmlspecialchars(trim(strip_tags($definition)), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        }
        $html = self::children($body);
        // Paragraphs left empty by what went (a picture, a line break alone).
        $html = (string) preg_replace('~<p>(?:\s|<br>)*</p>~', '', $html);
        return trim($html);
    }

    private static function children(\DOMNode $node): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $out .= self::text($child->data);
            } elseif ($child instanceof \DOMElement) {
                $out .= self::element($child);
            }
        }
        return $out;
    }

    private static function element(\DOMElement $element): string
    {
        $name = strtolower($element->tagName);
        if (in_array($name, self::DROPPED, true)) {
            return '';
        }
        if ($name === 'a') {
            $href = trim($element->getAttribute('href'));
            if (str_starts_with(strtolower($href), 'bword://')) {
                $word = rawurldecode(substr($href, 8));
                $word = trim((string) preg_replace('/\s+/u', ' ', $word));
                if ($word !== '' && mb_strlen($word) <= Dictionaries::MAX_WORD) {
                    return '<a data-word="' . self::text($word) . '">' . self::children($element) . '</a>';
                }
            }
            return self::children($element);
        }
        if ($name === 'span') {
            $classes = preg_split('/\s+/', strtolower($element->getAttribute('class'))) ?: [];
            return in_array('ipa', $classes, true) ? '<span class="ipa">' . self::children($element) . '</span>' : self::children($element);
        }
        $name = self::RENAMED[$name] ?? $name;
        if (!in_array($name, self::KEPT, true)) {
            return self::children($element);
        }
        if (in_array($name, self::VOID, true)) {
            return '<' . $name . '>';
        }
        $attributes = '';
        if ($name === 'td' || $name === 'th') {
            foreach (['colspan', 'rowspan'] as $span) {
                $value = $element->getAttribute($span);
                if (preg_match('/^[1-9]\d?$/', $value) === 1) {
                    $attributes .= ' ' . $span . '="' . $value . '"';
                }
            }
        }
        return '<' . $name . $attributes . '>' . self::children($element) . '</' . $name . '>';
    }

    private static function text(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}

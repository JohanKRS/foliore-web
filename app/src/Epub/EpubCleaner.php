<?php

declare(strict_types=1);

namespace Foliore\Epub;

use Foliore\Storage\TempFiles;

/**
 * Clean EPUB: a copy of a book's EPUB with only what a reader needs, and
 * what was broken mended, by rules and without AI. Each kind of change is
 * counted, for the dialog that offers it, and can be left out (skip):
 *
 * - links: links to web sites, and links to files the EPUB doesn't have,
 *   become their text. Links inside the book (notes, contents) stay.
 * - scripts: scripts, forms, frames, sound and video.
 * - fonts: fonts embedded in the EPUB, and their @font-face rules.
 * - styles: what the publisher's styles say about the font, its size, line
 *   spacing, colours, justification, hyphenation and the page's margins,
 *   which the reader's own settings decide. Italics, bold, centring and
 *   indents stay. Counted in chapters.
 * - broken: chapters that aren't well-formed XHTML, read as a browser does
 *   and written again.
 * - missing: pictures whose file the EPUB doesn't have (their alt text
 *   stays); chapters: chapters of the spine it doesn't have.
 * - toc: contents entries that go nowhere (a file it doesn't have goes; a
 *   place in a chapter that isn't there leads to the chapter).
 * - pages: the printed book's page numbers in the text ([12], "pagenum").
 * - hyphens: words split at the end of a line (esme-<br/>ralda), joined as
 *   the book itself writes them elsewhere, and soft hyphens.
 * - breaks: line breaks in the middle of a sentence, and a paragraph cut in
 *   two at a page of the printed book, joined again.
 * - empty: empty paragraphs (one between scenes stays, unless the book puts
 *   one between all its paragraphs).
 * - images: pictures larger than any reading screen, made smaller (never
 *   taken out).
 * - unused: files that nothing in the book uses.
 *
 * Only what changed is written again; every other entry is copied as it is.
 */
final class EpubCleaner
{
    public const KINDS = ['links', 'scripts', 'fonts', 'styles', 'broken', 'missing', 'chapters', 'toc', 'pages', 'hyphens', 'breaks', 'empty', 'images', 'unused'];
    /** The longest side of a picture after cleaning: more than any reading screen (a Kindle Colorsoft's is 1680). */
    public const MAX_IMAGE = 2000;
    /** Pictures larger than this are left as they are, for the memory gd needs to read them. */
    private const MAX_PIXELS = 40_000_000;
    /** A line or paragraph this long, cut without a full stop, was cut by the printed page. */
    private const LINE = 40;

    private const XHTML = 'http://www.w3.org/1999/xhtml';
    private const OPS = 'http://www.idpf.org/2007/ops';
    private const XLINK = 'http://www.w3.org/1999/xlink';
    private const DOC_TYPES = ['application/xhtml+xml', 'text/html'];
    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/svg+xml'];
    private const DROP = ['script', 'noscript', 'form', 'input', 'button', 'select', 'textarea', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'audio', 'video'];
    private const VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];
    /** Containers of poems, whose short lines and line breaks are the poem's own. */
    private const VERSE = '/\b(poe?m|poetry|verse|stanza|lyric|song|linegroup|line-group|lg)\b/i';

    private EpubArchive $archive;
    private string $opfPath = '';
    private ?\DOMDocument $opf = null;
    private bool $opfChanged = false;
    /** @var array<string, array{id: string, path: string, type: string, properties: string, node: \DOMElement}> by path */
    private array $items = [];
    /** @var array<string, int> */
    private array $counts = [];
    /** @var array<string, int> */
    private array $bytes = [];
    /** @var array<string, string> entry => its new bytes */
    private array $changes = [];
    /** @var array<string, true> entries to leave out */
    private array $removed = [];
    /** @var array<string, true> */
    private array $skip = [];
    /** @var array<string, true> lowercased words of the book, written whole */
    private array $words = [];
    /** @var array<string, array<string, true>> document => the ids in it */
    private array $ids = [];
    /** @var array<string, true> entries something refers to */
    private array $used = [];
    /** @var array<string, true> stylesheets whose rules changed */
    private array $restyled = [];

    /**
     * Writes the cleaned copy of $source to $destination, unless nothing
     * is to change (then changed is false and nothing is written).
     *
     * @param list<string> $skip kinds of change to leave out
     * @return array{changed: bool, findings: list<array{kind: string, count: int, bytes?: int}>, size: int, cleanedSize: int}
     */
    public static function clean(string $source, string $destination, array $skip = [], ?TempFiles $temp = null): array
    {
        $cleaner = new self();
        $cleaner->skip = array_fill_keys($skip, true);
        $cleaner->archive = EpubArchive::open($source);
        try {
            $cleaner->run();
            $findings = [];
            foreach (self::KINDS as $kind) {
                if (($cleaner->counts[$kind] ?? 0) > 0) {
                    $findings[] = ['kind' => $kind, 'count' => $cleaner->counts[$kind]] + (isset($cleaner->bytes[$kind]) ? ['bytes' => $cleaner->bytes[$kind]] : []);
                }
            }
            $size = (int) filesize($source);
            $active = array_filter($findings, static fn (array $finding): bool => !isset($cleaner->skip[$finding['kind']]));
            if ($active === [] || ($cleaner->changes === [] && $cleaner->removed === [])) {
                return ['changed' => false, 'findings' => $findings, 'size' => $size, 'cleanedSize' => $size];
            }
            $cleaner->write($destination, $temp);
        } finally {
            $cleaner->archive->close();
        }
        clearstatcache(true, $destination);
        return ['changed' => true, 'findings' => $findings, 'size' => $size, 'cleanedSize' => (int) filesize($destination)];
    }

    private function run(): void
    {
        $container = $this->archive->readText('META-INF/container.xml');
        if ($container === null || preg_match('/<(?:\w+:)?rootfile\s[^>]*?full-path\s*=\s*["\']([^"\']+)["\']/i', $container, $match) !== 1) {
            return;
        }
        $this->opfPath = EpubParser::cleanXmlText($match[1]);
        $package = $this->archive->readText($this->opfPath);
        $opf = $package === null ? null : self::xml($package);
        if ($opf === null) {
            return;
        }
        $this->opf = $opf;
        foreach ($opf->getElementsByTagNameNS('*', 'item') as $item) {
            $href = $item->getAttribute('href');
            if ($href === '' || preg_match('/^[a-z][a-z0-9+.-]*:/i', $href) === 1) {
                continue;
            }
            $path = EpubParser::resolveRelative($this->opfPath, $href);
            $this->items[$path] = ['id' => $item->getAttribute('id'), 'path' => $path, 'type' => strtolower(trim($item->getAttribute('media-type'))),
                'properties' => $item->getAttribute('properties'), 'node' => $item];
        }
        $this->chapters($opf);

        $documents = [];
        foreach ($this->items as $path => $item) {
            if (in_array($item['type'], self::DOC_TYPES, true) && $this->archive->has($path)) {
                $documents[$path] = $item;
            }
        }
        // The book's words, written whole, to tell a word split at a line's end from a compound one.
        $parsed = [];
        foreach ($documents as $path => $item) {
            $parsed[$path] = $this->load($path);
            if ($parsed[$path] !== null) {
                $this->learnWords($parsed[$path]['doc']);
            }
        }
        $fonts = $this->fontFiles();
        $sheets = [];
        foreach ($this->items as $path => $item) {
            if ($item['type'] === 'text/css' && $this->archive->has($path)) {
                $sheets[$path] = $this->cleanSheet($path, $fonts);
            }
        }
        $nav = null;
        foreach ($documents as $path => $item) {
            $loaded = $parsed[$path];
            if ($loaded === null) {
                continue;
            }
            if (preg_match('/\bnav\b/', $item['properties']) === 1) {
                $nav = [$path, $loaded];
                $this->noteIds($path, $loaded['doc']);
                continue;
            }
            $this->cleanDocument($path, $loaded, $sheets);
        }
        if ($nav !== null) {
            $this->cleanNav($nav[0], $nav[1]);
        }
        $this->cleanNcx();
        $this->shrinkImages();
        $this->dropFonts($fonts);
        $this->dropUnused($documents);
        if ($this->opfChanged) {
            $this->changes[$this->opfPath] = (string) $opf->saveXML();
        }
    }

    /** Spine entries whose chapter the EPUB doesn't have: taken out of the reading order. */
    private function chapters(\DOMDocument $opf): void
    {
        $byId = [];
        foreach ($this->items as $item) {
            $byId[$item['id']] = $item;
        }
        foreach (iterator_to_array($opf->getElementsByTagNameNS('*', 'itemref')) as $ref) {
            $item = $byId[$ref->getAttribute('idref')] ?? null;
            if ($item !== null && $this->archive->has($item['path'])) {
                continue;
            }
            $this->count('chapters');
            if ($this->doing('chapters')) {
                $ref->parentNode?->removeChild($ref);
                if ($item !== null) {
                    $item['node']->parentNode?->removeChild($item['node']);
                    unset($this->items[$item['path']]);
                }
                $this->opfChanged = true;
            }
        }
    }

    // --- Chapters --------------------------------------------------------------

    /** @return array{doc: \DOMDocument, broken: bool, html: bool}|null */
    private function load(string $path): ?array
    {
        $source = $this->archive->readText($path);
        if ($source === null) {
            return null;
        }
        $doc = self::xml(self::numericEntities($source));
        if ($doc !== null) {
            return ['doc' => $doc, 'broken' => false, 'html' => false];
        }
        $html = new \DOMDocument();
        $flags = LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT;
        $body = (string) preg_replace('/^\s*<\?xml[^>]*>/', '', $source);
        if (@$html->loadHTML('<?xml encoding="UTF-8">' . $body, $flags) === false || $html->documentElement === null) {
            return null;
        }
        return ['doc' => $html, 'broken' => true, 'html' => true];
    }

    /** @param array<string, bool> $sheets stylesheet => whether its rules changed */
    private function cleanDocument(string $path, array $loaded, array $sheets): void
    {
        $doc = $loaded['doc'];
        $broken = $loaded['broken'];
        if ($broken) {
            $this->count('broken');
            if (!$this->doing('broken')) {
                $this->noteIds($path, $doc);
                $this->noteReferences($path, $doc);
                return;
            }
        }
        $before = $this->counts;
        $changed = $broken;
        $restyled = false;
        $xpath = new \DOMXPath($doc);

        // Scripts, forms, frames, sound and video; handlers of events.
        foreach (self::DROP as $name) {
            foreach (iterator_to_array($this->byName($doc, $name)) as $element) {
                if ($element->parentNode !== null) {
                    $this->count('scripts');
                    if ($this->doing('scripts')) {
                        $element->parentNode->removeChild($element);
                    }
                }
            }
        }
        foreach (iterator_to_array($xpath->query('//@*[starts-with(local-name(), "on")]') ?: []) as $attribute) {
            if ($attribute instanceof \DOMAttr && preg_match('/^on[a-z]+$/', $attribute->name) === 1) {
                $this->count('scripts');
                if ($this->doing('scripts')) {
                    $attribute->ownerElement?->removeAttributeNode($attribute);
                }
            }
        }

        // Links out of the book, or to files it doesn't have, become their text.
        foreach (iterator_to_array($this->byName($doc, 'a')) as $link) {
            $href = trim($link->getAttribute('href'));
            if ($href === '' || str_starts_with($href, '#')) {
                continue;
            }
            $outside = preg_match('/^(https?|ftp|mailto|tel|javascript):|^www\./i', $href) === 1;
            if (!$outside && ($this->archive->has(EpubParser::resolveRelative($path, $href)) || preg_match('/^[a-z][a-z0-9+.-]*:/i', $href) === 1)) {
                continue;
            }
            $this->count('links');
            if ($this->doing('links')) {
                self::unwrap($link);
            }
        }

        // Pictures whose file isn't there: their alt text instead.
        foreach (iterator_to_array($this->byName($doc, 'img')) as $image) {
            $src = trim($image->getAttribute('src'));
            if ($src === '' || preg_match('/^[a-z][a-z0-9+.-]*:/i', $src) === 1 || $this->archive->has(EpubParser::resolveRelative($path, $src))) {
                continue;
            }
            $this->count('missing');
            if ($this->doing('missing')) {
                $alt = trim($image->getAttribute('alt'));
                if ($alt !== '') {
                    $image->parentNode?->insertBefore($doc->createTextNode($alt), $image);
                }
                $image->parentNode?->removeChild($image);
            }
        }
        foreach (iterator_to_array($doc->getElementsByTagNameNS('*', 'image')) as $image) {
            $href = $image->getAttributeNS(self::XLINK, 'href') ?: $image->getAttribute('href');
            if ($href === '' || $this->archive->has(EpubParser::resolveRelative($path, $href))) {
                continue;
            }
            $this->count('missing');
            if ($this->doing('missing')) {
                $image->parentNode?->removeChild($image);
            }
        }
        // A stylesheet that isn't there is dropped quietly: nothing shows of it.
        foreach (iterator_to_array($this->byName($doc, 'link')) as $link) {
            $href = $link->getAttribute('href');
            if (preg_match('/\bstylesheet\b/i', $link->getAttribute('rel')) === 1 && $href !== '' && preg_match('/^[a-z][a-z0-9+.-]*:/i', $href) !== 1
                && !$this->archive->has(EpubParser::resolveRelative($path, $href)) && $this->doing('styles')) {
                $link->parentNode?->removeChild($link);
                $changed = true;
            }
        }

        $this->pageNumbers($doc, $xpath);

        // The publisher's look: <font>, <style> and style="".
        if ($this->doing('styles') || $this->doing('fonts')) {
            foreach (iterator_to_array($this->byName($doc, 'font')) as $font) {
                if ($this->doing('styles')) {
                    self::unwrap($font);
                    $restyled = true;
                }
            }
            foreach (iterator_to_array($this->byName($doc, 'style')) as $style) {
                $css = $style->textContent;
                $clean = self::filterCss($css, $this->doing('fonts'), $this->doing('styles'));
                if ($clean !== $css) {
                    while ($style->firstChild !== null) {
                        $style->removeChild($style->firstChild);
                    }
                    $style->appendChild($doc->createTextNode($clean));
                    $restyled = true;
                }
            }
            if ($this->doing('styles')) {
                foreach (iterator_to_array($xpath->query('//*[@style]') ?: []) as $element) {
                    if (!$element instanceof \DOMElement) {
                        continue;
                    }
                    $style = $element->getAttribute('style');
                    $clean = trim(self::filterDeclarations($style, strtolower($element->localName ?? '')));
                    if ($clean !== trim($style)) {
                        $clean === '' ? $element->removeAttribute('style') : $element->setAttribute('style', $clean);
                        $restyled = true;
                    }
                }
            }
        }
        // A chapter whose stylesheet changed counts too, though only the stylesheet is written again.
        $linked = false;
        foreach ($this->byName($doc, 'link') as $link) {
            $href = $link->getAttribute('href');
            if ($href !== '' && ($sheets[EpubParser::resolveRelative($path, $href)] ?? false)) {
                $linked = true;
            }
        }
        if ($restyled || $linked) {
            $this->count('styles');
        }

        $this->text($doc);
        $this->emptyParagraphs($doc);

        $changed = $changed || $restyled || $this->changedKindsBut($before, $linked ? 'styles' : null);
        $this->noteIds($path, $doc);
        $this->noteReferences($path, $doc);
        if ($changed) {
            $this->changes[$path] = self::serialize($doc, $loaded['html']);
        }
    }

    /** Whether a kind counted since $before (but $except) is one being done here. */
    private function changedKindsBut(array $before, ?string $except): bool
    {
        foreach ($this->counts as $kind => $count) {
            if ($kind !== $except && $count !== ($before[$kind] ?? 0) && $this->doing($kind)) {
                return true;
            }
        }
        return false;
    }

    /** The printed book's page numbers: Gutenberg's pagenum, [12], [Pg 12], and the text of a page break. */
    private function pageNumbers(\DOMDocument $doc, \DOMXPath $xpath): void
    {
        $marks = [];
        foreach ($xpath->query('//*[@class]') ?: [] as $element) {
            if ($element instanceof \DOMElement && preg_match('/\b(page-?num(ber)?|pageno|pgnum|page-?break)\b/i', $element->getAttribute('class')) === 1
                && self::looksLikePage($element->textContent)) {
                $marks[] = $element;
            }
        }
        foreach (['span', 'a', 'small', 'sup'] as $name) {
            foreach ($this->byName($doc, $name) as $element) {
                if (preg_match('/^\s*[\[{]\s*(p[gá]?|pag|page|pág|s|seite)?\.?\s*[0-9ivxlcdm]{1,6}\s*[\]}]\s*$/iu', $element->textContent) === 1) {
                    $marks[] = $element;
                }
            }
        }
        $xpath->registerNamespace('ops', self::OPS);
        foreach ($xpath->query('//*[@ops:type="pagebreak" or @*[name()="epub:type"]="pagebreak" or @role="doc-pagebreak"]') ?: [] as $element) {
            if ($element instanceof \DOMElement && trim($element->textContent) !== '' && self::looksLikePage($element->textContent)) {
                $marks[] = $element;
            }
        }
        $unique = [];
        foreach ($marks as $element) {
            $unique[spl_object_id($element)] = $element;
        }
        foreach ($unique as $element) {
            if ($element->parentNode === null) {
                continue;
            }
            $this->count('pages');
            if (!$this->doing('pages')) {
                continue;
            }
            // Its ids stay, empty, for the links and page lists that lead there.
            $ids = [];
            foreach ((new \DOMXPath($doc))->query('descendant-or-self::*[@id]', $element) ?: [] as $marked) {
                if ($marked instanceof \DOMElement) {
                    $ids[] = $marked->getAttribute('id');
                }
            }
            foreach ($ids as $id) {
                $anchor = $doc->createElementNS($doc->documentElement?->namespaceURI ?: null, 'span');
                $anchor->setAttribute('id', $id);
                $element->parentNode->insertBefore($anchor, $element);
            }
            $element->parentNode->removeChild($element);
        }
    }

    private static function looksLikePage(string $text): bool
    {
        $text = trim(str_replace("\u{A0}", ' ', $text));
        return $text !== '' && mb_strlen($text) <= 14 && preg_match('/[0-9]|^[\[{(]?\s*[ivxlcdm]+\s*[\]})]?$/i', $text) === 1;
    }

    /** Soft hyphens, words split at a line's end, and lines and paragraphs cut by the printed page. */
    private function text(\DOMDocument $doc): void
    {
        $xpath = new \DOMXPath($doc);
        foreach (iterator_to_array($xpath->query('//text()') ?: []) as $node) {
            if (!$node instanceof \DOMText || !str_contains($node->data, "\u{AD}")) {
                continue;
            }
            $this->count('hyphens', preg_match_all('/\p{L}*\x{AD}[\p{L}\x{AD}]*/u', $node->data));
            if ($this->doing('hyphens')) {
                $node->data = str_replace("\u{AD}", '', $node->data);
            }
        }
        foreach (iterator_to_array($this->byName($doc, 'br')) as $br) {
            if ($br->parentNode === null || self::inVerse($br)) {
                continue;
            }
            $before = $br->previousSibling;
            $after = $br->nextSibling;
            while ($after instanceof \DOMText && trim($after->data) === '' && $after->nextSibling !== null) {
                $after = $after->nextSibling;
            }
            if (!$before instanceof \DOMText || !$after instanceof \DOMText) {
                continue;
            }
            $left = rtrim($before->data);
            $right = ltrim($after->data);
            if (preg_match('/(\p{L}+)-$/u', $left, $start) === 1 && preg_match('/^(\p{Ll}\p{L}*)/u', $right, $end) === 1) {
                $this->count('hyphens');
                if ($this->doing('hyphens')) {
                    $joined = $this->knownWhole($start[1], $end[1]);
                    $before->data = ($joined ? substr($left, 0, -1) : $left) . $right;
                    self::removeBetween($before, $after);
                }
                continue;
            }
            $line = self::lineBefore($br);
            if (mb_strlen($line) >= self::LINE && preg_match('/[\p{L},]$/u', $left) === 1 && preg_match('/^\p{Ll}/u', $right) === 1) {
                $this->count('breaks');
                if ($this->doing('breaks')) {
                    $before->data = $left . ' ' . $right;
                    self::removeBetween($before, $after);
                }
            }
        }
        // A paragraph cut in two by the printed page: the first ends mid-sentence, the next starts in lowercase.
        foreach (iterator_to_array($this->byName($doc, 'p')) as $first) {
            if ($first->parentNode === null || self::inVerse($first)) {
                continue;
            }
            // Again while it goes on in the next one: a paragraph cut by two page ends.
            while (true) {
                $next = $first->nextSibling;
                while ($next instanceof \DOMText && trim($next->data) === '') {
                    $next = $next->nextSibling;
                }
                // Not lines of verse (a paragraph of lines with <br>), nor paragraphs set apart.
                if (!$next instanceof \DOMElement || strtolower($next->localName ?? '') !== 'p' || $next->getAttribute('class') !== $first->getAttribute('class')
                    || $next->getAttribute('style') !== $first->getAttribute('style') || $first->getElementsByTagName('br')->length > 0) {
                    break;
                }
                $left = rtrim(str_replace("\u{A0}", ' ', $first->textContent));
                $right = ltrim(str_replace("\u{A0}", ' ', $next->textContent));
                if (mb_strlen($left) < self::LINE || preg_match('/^\p{Ll}/u', $right) !== 1 || preg_match('/[\p{L},-]$/u', $left) !== 1) {
                    break;
                }
                $hyphen = preg_match('/(\p{L}+)-$/u', $left, $start) === 1 && preg_match('/^(\p{L}+)/u', $right, $end) === 1;
                $this->count($hyphen ? 'hyphens' : 'breaks');
                if (!$this->doing($hyphen ? 'hyphens' : 'breaks')) {
                    break;
                }
                self::join($doc, $first, $next, $hyphen && $this->knownWhole($start[1], $end[1]), !$hyphen);
            }
        }
    }

    /** $next's content at the end of $first, without its hyphen ($dropHyphen) or after a space ($space). */
    private static function join(\DOMDocument $doc, \DOMElement $first, \DOMElement $next, bool $dropHyphen, bool $space): void
    {
        $tail = $first->lastChild;
        while ($tail !== null && !$tail instanceof \DOMText && $tail->lastChild !== null) {
            $tail = $tail->lastChild;
        }
        if ($tail instanceof \DOMText) {
            $tail->data = rtrim($tail->data);
            if ($dropHyphen) {
                $tail->data = substr($tail->data, 0, -1);
            }
        }
        if ($space) {
            $first->appendChild($doc->createTextNode(' '));
        }
        // Its id stays, on an empty span where it began, for the links that lead there.
        if ($next->hasAttribute('id')) {
            $anchor = $doc->createElementNS($first->namespaceURI, 'span');
            $anchor->setAttribute('id', $next->getAttribute('id'));
            $first->appendChild($anchor);
        }
        $lead = true;
        while ($next->firstChild !== null) {
            $child = $next->firstChild;
            if ($lead && $child instanceof \DOMText) {
                $child->data = ltrim($child->data);
                $lead = false;
            }
            $first->appendChild($child);
        }
        $next->parentNode?->removeChild($next);
    }

    /** Whether the book writes $start.$end as one word elsewhere (rather than with its hyphen). */
    private function knownWhole(string $start, string $end): bool
    {
        $whole = mb_strtolower($start . $end);
        return isset($this->words[$whole]) || !isset($this->words[mb_strtolower($start . '-' . $end)]);
    }

    /** Empty paragraphs: all of them when the book puts one between its paragraphs, otherwise all but one between scenes. */
    private function emptyParagraphs(\DOMDocument $doc): void
    {
        $paragraphs = iterator_to_array($this->byName($doc, 'p'));
        $empty = array_values(array_filter($paragraphs, static fn (\DOMElement $p): bool => self::isEmpty($p)));
        if ($empty === []) {
            return;
        }
        // Spacing: one between (nearly) every two paragraphs; a few, in a short chapter too, are scene breaks.
        $spacing = count($empty) >= 3 && count($empty) >= 0.8 * (count($paragraphs) - count($empty));
        $isEmpty = [];
        foreach ($empty as $p) {
            $isEmpty[spl_object_id($p)] = true;
        }
        foreach ($empty as $p) {
            $previous = self::elementBefore($p);
            // At the start or the end: nothing but empty paragraphs before it, or after it.
            $first = self::onlyEmpty($p, 'previousSibling', $isEmpty);
            $last = self::onlyEmpty($p, 'nextSibling', $isEmpty);
            $run = $previous !== null && isset($isEmpty[spl_object_id($previous)]);
            if (!$spacing && !$first && !$last && !$run) {
                continue;
            }
            $this->count('empty');
            if ($this->doing('empty')) {
                $p->parentNode?->removeChild($p);
            }
        }
    }

    private static function isEmpty(\DOMElement $p): bool
    {
        if (trim(str_replace("\u{A0}", ' ', $p->textContent)) !== '') {
            return false;
        }
        foreach (['img', 'svg', 'image', 'hr', 'object', 'video', 'audio', 'math'] as $name) {
            if ($p->getElementsByTagName($name)->length > 0 || $p->getElementsByTagNameNS('*', $name)->length > 0) {
                return false;
            }
        }
        return !$p->hasAttribute('id');
    }

    private static function elementBefore(\DOMNode $node): ?\DOMElement
    {
        for ($at = $node->previousSibling; $at !== null; $at = $at->previousSibling) {
            if ($at instanceof \DOMElement) {
                return $at;
            }
            if ($at instanceof \DOMText && trim($at->data) !== '') {
                return null;
            }
        }
        return null;
    }

    /** @param array<int, true> $isEmpty */
    private static function onlyEmpty(\DOMNode $node, string $way, array $isEmpty): bool
    {
        for ($at = $node->{$way}; $at !== null; $at = $at->{$way}) {
            if ($at instanceof \DOMElement && !isset($isEmpty[spl_object_id($at)]) || $at instanceof \DOMText && trim($at->data) !== '') {
                return false;
            }
        }
        return true;
    }

    private static function inVerse(\DOMNode $node): bool
    {
        for ($at = $node; $at instanceof \DOMElement; $at = $at->parentNode) {
            if (preg_match(self::VERSE, $at->getAttribute('class') . ' ' . $at->getAttributeNS(self::OPS, 'type')) === 1) {
                return true;
            }
        }
        return false;
    }

    /** The text from the line break before $br (or the paragraph's start) to $br. */
    private static function lineBefore(\DOMElement $br): string
    {
        $text = '';
        for ($at = $br->previousSibling; $at !== null; $at = $at->previousSibling) {
            if ($at instanceof \DOMElement && strtolower($at->localName ?? '') === 'br') {
                break;
            }
            $text = $at->textContent . $text;
        }
        return trim($text);
    }

    /** Removes the nodes after $from up to and with $to, which joins them into $from. */
    private static function removeBetween(\DOMText $from, \DOMText $to): void
    {
        while ($from->nextSibling !== null && $from->nextSibling !== $to) {
            $from->parentNode?->removeChild($from->nextSibling);
        }
        $to->parentNode?->removeChild($to);
    }

    private function learnWords(\DOMDocument $doc): void
    {
        $text = str_replace("\u{AD}", '', (string) $doc->documentElement?->textContent);
        if (preg_match_all('/\p{L}+(?:-\p{L}+)*/u', $text, $matches) > 0) {
            foreach ($matches[0] as $word) {
                $this->words[mb_strtolower($word)] = true;
            }
        }
    }

    // --- Contents --------------------------------------------------------------

    private function cleanNav(string $path, array $loaded): void
    {
        $doc = $loaded['doc'];
        $changed = false;
        foreach (iterator_to_array($this->byName($doc, 'a')) as $link) {
            $href = trim($link->getAttribute('href'));
            if ($href === '') {
                continue;
            }
            if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $href) === 1) {
                $this->count('links');
                if ($this->doing('links')) {
                    self::unwrap($link);
                    $changed = true;
                }
                continue;
            }
            $fixed = $this->fixTarget($path, $href);
            if ($fixed === $href) {
                continue;
            }
            $this->count('toc');
            if (!$this->doing('toc')) {
                continue;
            }
            $changed = true;
            if ($fixed !== null) {
                $link->setAttribute('href', $fixed);
                continue;
            }
            $item = $link->parentNode;
            $nested = $item instanceof \DOMElement ? $item->getElementsByTagName('ol')->length + $item->getElementsByTagNameNS('*', 'ol')->length : 0;
            if ($item instanceof \DOMElement && strtolower($item->localName ?? '') === 'li' && $nested === 0) {
                $item->parentNode?->removeChild($item);
            } else {
                $span = $doc->createElementNS($doc->documentElement?->namespaceURI ?: null, 'span');
                while ($link->firstChild !== null) {
                    $span->appendChild($link->firstChild);
                }
                $link->parentNode?->replaceChild($span, $link);
            }
        }
        $this->noteReferences($path, $doc);
        if ($changed || $loaded['broken'] && $this->doing('broken')) {
            if ($loaded['broken']) {
                $this->count('broken');
            }
            $this->changes[$path] = self::serialize($doc, $loaded['html']);
        }
    }

    private function cleanNcx(): void
    {
        foreach ($this->items as $path => $item) {
            if ($item['type'] !== 'application/x-dtbncx+xml' || !$this->archive->has($path)) {
                continue;
            }
            $source = $this->archive->readText($path);
            $doc = $source === null ? null : self::xml(self::numericEntities($source));
            if ($doc === null) {
                continue;
            }
            $changed = false;
            foreach (iterator_to_array($doc->getElementsByTagNameNS('*', 'content')) as $content) {
                $src = $content->getAttribute('src');
                $fixed = $this->fixTarget($path, $src);
                $this->used[EpubParser::resolveRelative($path, $src)] = true;
                if ($fixed === $src) {
                    continue;
                }
                $this->count('toc');
                if (!$this->doing('toc')) {
                    continue;
                }
                $changed = true;
                if ($fixed !== null) {
                    $content->setAttribute('src', $fixed);
                    continue;
                }
                // The entry goes; the entries under it take its place.
                $point = $content->parentNode;
                if ($point instanceof \DOMElement && $point->parentNode !== null) {
                    foreach (iterator_to_array($point->childNodes) as $child) {
                        if ($child instanceof \DOMElement && $child->localName === 'navPoint') {
                            $point->parentNode->insertBefore($child, $point);
                        }
                    }
                    $point->parentNode->removeChild($point);
                }
            }
            if ($changed) {
                $this->changes[$path] = (string) $doc->saveXML();
            }
        }
    }

    /** A contents target as it should be: the same, without a place that isn't there, or null when its file isn't there. */
    private function fixTarget(string $from, string $href): ?string
    {
        $file = EpubParser::resolveRelative($from, $href);
        if ($file === '' || !$this->archive->has($file)) {
            return null;
        }
        $hash = strpos($href, '#');
        if ($hash === false) {
            return $href;
        }
        $id = rawurldecode(substr($href, $hash + 1));
        if ($id === '' || !isset($this->ids[$file]) || isset($this->ids[$file][$id])) {
            return $href;
        }
        return substr($href, 0, $hash);
    }

    private function noteIds(string $path, \DOMDocument $doc): void
    {
        $ids = [];
        foreach ((new \DOMXPath($doc))->query('//*[@id]') ?: [] as $element) {
            if ($element instanceof \DOMElement) {
                $ids[$element->getAttribute('id')] = true;
            }
        }
        foreach ((new \DOMXPath($doc))->query('//*[@name]') ?: [] as $element) {
            if ($element instanceof \DOMElement) {
                $ids[$element->getAttribute('name')] = true;
            }
        }
        $this->ids[$path] = $ids;
    }

    // --- Styles and fonts ------------------------------------------------------

    /** @param array<string, true> $fonts @return bool whether the publisher's look in it changed */
    private function cleanSheet(string $path, array $fonts): bool
    {
        $css = (string) $this->archive->readText($path);
        $dropFonts = $this->doing('fonts') && $fonts !== [];
        $clean = self::filterCss($css, $dropFonts, $this->doing('styles'));
        $this->sheetReferences($path, $clean);
        if ($clean !== $css) {
            $this->changes[$path] = $clean;
        }
        // Only the publisher's look counts for the chapters that use the sheet, not its @font-face rules.
        return $this->doing('styles') && $clean !== self::filterCss($css, $dropFonts, false);
    }

    /**
     * A stylesheet without what the reader decides itself: @font-face rules
     * (when $fonts) and the declarations filterDeclarations takes out (when
     * $styles), with @media and @supports read inside.
     */
    public static function filterCss(string $css, bool $fonts, bool $styles): string
    {
        $out = '';
        $length = strlen($css);
        $at = 0;
        while ($at < $length) {
            $open = self::next($css, $at, ['{', ';', '}']);
            if ($open === null) {
                $out .= substr($css, $at);
                break;
            }
            [$position, $char] = $open;
            $prelude = substr($css, $at, $position - $at);
            if ($char !== '{') {
                // A statement (@import, @charset) or a stray brace.
                $statement = substr($css, $at, $position - $at + 1);
                if (!($styles && preg_match('/^\s*@import\s+(url\()?\s*["\']?https?:/i', $statement) === 1)) {
                    $out .= $statement;
                }
                $at = $position + 1;
                continue;
            }
            $close = self::matchingBrace($css, $position);
            $block = substr($css, $position + 1, $close - $position - 1);
            $name = strtolower(trim($prelude));
            if (str_starts_with(ltrim(preg_replace('#/\*.*?\*/#s', '', $name) ?? $name), '@font-face')) {
                if (!$fonts) {
                    $out .= $prelude . '{' . $block . '}';
                }
            } elseif (preg_match('/^\s*(\/\*.*?\*\/\s*)*@(media|supports|document|layer)\b/is', $prelude) === 1) {
                $out .= $prelude . '{' . self::filterCss($block, $fonts, $styles) . '}';
            } elseif ($styles && !str_starts_with(ltrim($name), '@')) {
                $declarations = self::filterDeclarations($block, (string) preg_replace('#/\*.*?\*/#s', '', $prelude));
                $out .= $prelude . '{' . ($declarations === trim($block) ? $block : ($declarations === '' ? '' : ' ' . $declarations . ' ')) . '}';
            } else {
                $out .= $prelude . '{' . $block . '}';
            }
            $at = $close + 1;
        }
        return $out;
    }

    /**
     * Declarations without the font, its size, line spacing, colours,
     * justification and hyphenation, which the reader's settings decide, nor
     * the page's margins (on html and body). A monospaced font stays, and so
     * does a size relative to the text around it.
     */
    public static function filterDeclarations(string $block, string $selector): string
    {
        $page = preg_match('/(^|[\s,>+~])(html|body)\b/i', $selector) === 1;
        $kept = [];
        $changed = false;
        foreach (self::split($block, ';') as $declaration) {
            if (trim($declaration) === '') {
                continue;
            }
            $colon = strpos($declaration, ':');
            if ($colon === false) {
                $kept[] = trim($declaration);
                continue;
            }
            $property = strtolower(trim(substr($declaration, 0, $colon)));
            $value = strtolower(trim(substr($declaration, $colon + 1)));
            $drop = match (true) {
                $property === 'font-family' => !str_contains($value, 'monospace'),
                $property === 'font-size' => $page || preg_match('/\d(px|pt|pc|cm|mm|in|q)\b/', $value) === 1,
                $property === 'font' => true,
                $property === 'line-height', $property === 'color', $property === 'background', $property === 'background-color', $property === 'background-image' => true,
                in_array($property, ['hyphens', '-webkit-hyphens', '-moz-hyphens', '-ms-hyphens', '-epub-hyphens', 'adobe-hyphenate', 'hyphenate', '-webkit-hyphenate-limit-before'], true) => true,
                $property === 'text-align' => preg_match('/^(justify|left|start)\b/', $value) === 1,
                $page && (str_starts_with($property, 'margin') || str_starts_with($property, 'padding') || $property === 'width' || $property === 'max-width') => true,
                default => false,
            };
            if ($drop) {
                $changed = true;
                if ($property === 'font') {
                    // The shorthand's style and weight stay: italics and bold are the author's.
                    $keep = [];
                    if (preg_match('/\b(italic|oblique)\b/', $value, $style) === 1) {
                        $keep[] = 'font-style: ' . $style[1];
                    }
                    if (preg_match('/\b(bold|bolder|lighter|[1-9]00)\b/', $value, $weight) === 1) {
                        $keep[] = 'font-weight: ' . $weight[1];
                    }
                    array_push($kept, ...$keep);
                }
                continue;
            }
            $kept[] = trim($declaration);
        }
        return $changed ? implode('; ', $kept) . ($kept === [] ? '' : ';') : trim($block);
    }

    /** @return array<string, true> the embedded fonts, by entry */
    private function fontFiles(): array
    {
        $fonts = [];
        foreach ($this->items as $path => $item) {
            if (str_starts_with($item['type'], 'font/') || str_contains($item['type'], 'font') || $item['type'] === 'application/vnd.ms-opentype'
                || preg_match('/\.(ttf|otf|woff2?|eot)$/i', $path) === 1) {
                $fonts[$path] = true;
            }
        }
        foreach ($this->archive->listEntries() as $entry) {
            if (preg_match('/\.(ttf|otf|woff2?|eot)$/i', $entry) === 1) {
                $fonts[$entry] = true;
            }
        }
        if ($fonts !== []) {
            $this->count('fonts', count($fonts));
            $this->bytes['fonts'] = array_sum(array_map(fn (string $path): int => (int) $this->archive->size($path), array_keys($fonts)));
        }
        return $fonts;
    }

    /** @param array<string, true> $fonts */
    private function dropFonts(array $fonts): void
    {
        if (!$this->doing('fonts')) {
            return;
        }
        foreach (array_keys($fonts) as $path) {
            $this->remove($path);
        }
    }

    // --- Pictures and files ----------------------------------------------------

    /** @return list<string> the cover pictures the package names (cover-image, or the EPUB 2 meta) */
    private function covers(): array
    {
        $covers = [];
        $byId = [];
        foreach ($this->items as $path => $item) {
            $byId[$item['id']] = $path;
            if (preg_match('/\bcover-image\b/', $item['properties']) === 1) {
                $covers[] = $path;
            }
        }
        foreach ($this->opf?->getElementsByTagNameNS('*', 'meta') ?? [] as $meta) {
            if (strtolower($meta->getAttribute('name')) === 'cover' && isset($byId[$meta->getAttribute('content')])) {
                $covers[] = $byId[$meta->getAttribute('content')];
            }
        }
        return array_values(array_unique($covers));
    }

    /**
     * Pictures far larger than a screen, made smaller in their own format.
     * Not the cover: it is the book's, as the library has it.
     */
    private function shrinkImages(): void
    {
        if (!function_exists('imagecreatefromstring')) {
            return;
        }
        $covers = $this->covers();
        foreach ($this->items as $path => $item) {
            if (!in_array($item['type'], ['image/jpeg', 'image/png', 'image/webp'], true) || !$this->archive->has($path) || in_array($path, $covers, true)) {
                continue;
            }
            $size = (int) $this->archive->size($path);
            $bytes = $this->archive->readBytes($path);
            $info = $bytes === null ? false : @getimagesizefromstring($bytes);
            if ($info === false || max($info[0], $info[1]) <= self::MAX_IMAGE || $info[0] * $info[1] > self::MAX_PIXELS) {
                continue;
            }
            $smaller = self::shrink((string) $bytes, $item['type'], $info[0], $info[1]);
            if ($smaller === null || strlen($smaller) >= $size) {
                continue;
            }
            $this->count('images');
            $this->bytes['images'] = ($this->bytes['images'] ?? 0) + $size;
            if ($this->doing('images')) {
                $this->changes[$path] = $smaller;
            }
        }
    }

    private static function shrink(string $bytes, string $type, int $width, int $height): ?string
    {
        if ($type === 'image/webp' && !function_exists('imagewebp')) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return null;
        }
        $scale = self::MAX_IMAGE / max($width, $height);
        $resized = imagescale($image, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)), IMG_BICUBIC);
        imagedestroy($image);
        if ($resized === false) {
            return null;
        }
        ob_start();
        if ($type === 'image/png') {
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
            imagepng($resized, null, 9);
        } elseif ($type === 'image/webp') {
            imagewebp($resized, null, 85);
        } else {
            imageinterlace($resized, true);
            imagejpeg($resized, null, 85);
        }
        imagedestroy($resized);
        $out = (string) ob_get_clean();
        return $out === '' ? null : $out;
    }

    /** Files nothing in the book uses: entries the package doesn't list, and its pictures, styles, fonts and scripts nothing refers to. */
    private function dropUnused(array $documents): void
    {
        $opf = $this->opf;
        if ($opf === null) {
            return;
        }
        // What the package itself points to: the cover, the contents, fallbacks.
        $byId = [];
        foreach ($this->items as $path => $item) {
            $byId[$item['id']] = $path;
            if (preg_match('/\bnav\b/', $item['properties']) === 1) {
                $this->used[$path] = true;
            }
        }
        foreach ($this->covers() as $path) {
            $this->used[$path] = true;
        }
        foreach ($this->items as $item) {
            foreach (['fallback', 'media-overlay'] as $attribute) {
                $target = $item['node']->getAttribute($attribute);
                if ($target !== '' && isset($byId[$target])) {
                    $this->used[$byId[$target]] = true;
                }
            }
        }
        foreach ($opf->getElementsByTagNameNS('*', 'reference') as $reference) {
            $this->used[EpubParser::resolveRelative($this->opfPath, $reference->getAttribute('href'))] = true;
        }
        $spine = $opf->getElementsByTagNameNS('*', 'spine')->item(0);
        if ($spine instanceof \DOMElement && isset($byId[$spine->getAttribute('toc')])) {
            $this->used[$byId[$spine->getAttribute('toc')]] = true;
        }
        $unused = [];
        foreach ($this->archive->listEntries() as $entry) {
            if (str_ends_with($entry, '/') || $entry === 'mimetype' || str_starts_with($entry, 'META-INF/') || $entry === $this->opfPath || isset($this->removed[$entry])) {
                continue;
            }
            $item = $this->items[$entry] ?? null;
            if ($item === null) {
                $unused[] = $entry;
                continue;
            }
            $kind = $item['type'];
            $removable = in_array($kind, self::IMAGE_TYPES, true) || $kind === 'text/css' || str_contains($kind, 'javascript') || str_contains($kind, 'ecmascript')
                || str_starts_with($kind, 'audio/') || str_starts_with($kind, 'video/');
            if ($removable && !isset($this->used[$entry])) {
                $unused[] = $entry;
            }
        }
        if ($unused === []) {
            return;
        }
        $this->count('unused', count($unused));
        $this->bytes['unused'] = array_sum(array_map(fn (string $path): int => (int) $this->archive->size($path), $unused));
        if ($this->doing('unused')) {
            foreach ($unused as $entry) {
                $this->remove($entry);
            }
        }
    }

    /** Takes an entry out of the archive and the package. */
    private function remove(string $path): void
    {
        $this->removed[$path] = true;
        unset($this->changes[$path]);
        $item = $this->items[$path] ?? null;
        if ($item !== null && $item['node']->parentNode !== null) {
            $item['node']->parentNode->removeChild($item['node']);
            $this->opfChanged = true;
        }
    }

    /** What a chapter refers to: pictures, styles, scripts, other chapters. */
    private function noteReferences(string $path, \DOMDocument $doc): void
    {
        $xpath = new \DOMXPath($doc);
        foreach ($xpath->query('//@src | //@href | //@poster | //@data | //@*[local-name()="href"]') ?: [] as $attribute) {
            $value = trim((string) $attribute->nodeValue);
            if ($value !== '' && !str_starts_with($value, '#') && preg_match('/^[a-z][a-z0-9+.-]*:/i', $value) !== 1) {
                $this->used[EpubParser::resolveRelative($path, $value)] = true;
            }
        }
        foreach ($xpath->query('//@srcset') ?: [] as $attribute) {
            foreach (explode(',', (string) $attribute->nodeValue) as $candidate) {
                $url = strtok(trim($candidate), ' ');
                if (is_string($url) && $url !== '') {
                    $this->used[EpubParser::resolveRelative($path, $url)] = true;
                }
            }
        }
        foreach ($this->byName($doc, 'style') as $style) {
            $this->sheetReferences($path, $style->textContent);
        }
        foreach ($xpath->query('//@style') ?: [] as $attribute) {
            $this->sheetReferences($path, (string) $attribute->nodeValue);
        }
    }

    private function sheetReferences(string $path, string $css): void
    {
        if (preg_match_all('/url\(\s*["\']?([^"\')]+)["\']?\s*\)|@import\s+["\']([^"\']+)["\']/i', $css, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $url = trim($match[1] !== '' ? $match[1] : ($match[2] ?? ''));
                if ($url !== '' && preg_match('/^[a-z][a-z0-9+.-]*:/i', $url) !== 1) {
                    $this->used[EpubParser::resolveRelative($path, $url)] = true;
                }
            }
        }
    }

    // --- Writing ---------------------------------------------------------------

    private function write(string $destination, ?TempFiles $temp): void
    {
        $output = new \ZipArchive();
        if ($output->open($destination, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Cannot write the cleaned EPUB');
        }
        $parts = [];
        try {
            $mimetype = $this->archive->readBytes('mimetype');
            $output->addFromString('mimetype', $mimetype !== null && strlen($mimetype) <= 128 ? $mimetype : EpubParser::EPUB_MIME_TYPE);
            $output->setCompressionName('mimetype', \ZipArchive::CM_STORE);
            $budget = new ReadBudget(EpubArchive::EXPANDED_BYTES);
            foreach ($this->archive->listEntries() as $name) {
                if ($name === 'mimetype' || str_ends_with($name, '/') || isset($this->removed[$name])) {
                    continue;
                }
                if (array_key_exists($name, $this->changes)) {
                    $output->addFromString($name, $this->changes[$name]);
                } else {
                    $part = $temp !== null ? $temp->create('.part') : (string) tempnam(sys_get_temp_dir(), 'foliore-clean');
                    $parts[] = $part;
                    $handle = fopen($part, 'wb');
                    $this->archive->stream($name, static function (string $chunk) use ($handle): void {
                        fwrite($handle, $chunk);
                    }, $budget);
                    fclose($handle);
                    $output->addFile($part, $name);
                }
                $output->setCompressionName($name, preg_match('/\.(jpe?g|png|gif|webp|woff2?)$/i', $name) === 1 ? \ZipArchive::CM_STORE : \ZipArchive::CM_DEFLATE);
            }
            if (!$output->close()) {
                throw new \RuntimeException('Cannot write the cleaned EPUB');
            }
        } finally {
            foreach ($parts as $part) {
                @unlink($part);
            }
        }
    }

    /**
     * The chapter as XHTML that a browser reads the same way as XML: every
     * element closed explicitly but the void ones (an empty <p/> would open
     * a paragraph for an HTML parser, as the web's reader reads chapters).
     */
    private static function serialize(\DOMDocument $doc, bool $html): string
    {
        $doc->encoding = 'UTF-8';
        $root = $doc->documentElement;
        if ($root === null) {
            return '';
        }
        if ($html) {
            // Read as a browser reads it: written back as XHTML, in its namespace.
            $xml = (string) $doc->saveXML($root, LIBXML_NOEMPTYTAG);
            $xml = (string) preg_replace('/^<html\b(?![^>]*\bxmlns=)/i', '<html xmlns="' . self::XHTML . '"', $xml);
            foreach (['epub' => self::OPS, 'xlink' => self::XLINK] as $prefix => $uri) {
                if (str_contains($xml, ' ' . $prefix . ':') && !str_contains($xml, 'xmlns:' . $prefix . '=')) {
                    $xml = (string) preg_replace('/^<html\b/i', '<html xmlns:' . $prefix . '="' . $uri . '"', $xml);
                }
            }
            $out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<!DOCTYPE html>' . "\n" . $xml;
        } else {
            $out = (string) $doc->saveXML(null, LIBXML_NOEMPTYTAG);
        }
        return (string) preg_replace('#<(' . implode('|', self::VOID) . ')(\s[^<>]*?)?></\1>#i', '<$1$2/>', $out);
    }

    // --- Helpers ---------------------------------------------------------------

    private function count(string $kind, int $by = 1): void
    {
        $this->counts[$kind] = ($this->counts[$kind] ?? 0) + $by;
    }

    private function doing(string $kind): bool
    {
        return !isset($this->skip[$kind]);
    }

    /** @return \DOMNodeList<\DOMElement> */
    private function byName(\DOMDocument $doc, string $name): \DOMNodeList
    {
        $root = $doc->documentElement;
        return $root !== null && $root->namespaceURI !== null ? $doc->getElementsByTagNameNS($root->namespaceURI, $name) : $doc->getElementsByTagName($name);
    }

    /** Replaces an element with its children. */
    private static function unwrap(\DOMElement $element): void
    {
        $parent = $element->parentNode;
        if ($parent === null) {
            return;
        }
        while ($element->firstChild !== null) {
            $parent->insertBefore($element->firstChild, $element);
        }
        if ($element->hasAttribute('id')) {
            // Its id stays, for what leads there.
            $anchor = $element->ownerDocument?->createElementNS($element->namespaceURI ?: null, 'span');
            if ($anchor !== null) {
                $anchor->setAttribute('id', $element->getAttribute('id'));
                $parent->insertBefore($anchor, $element);
            }
        }
        $parent->removeChild($element);
    }

    private static function xml(string $source): ?\DOMDocument
    {
        $doc = new \DOMDocument();
        $doc->preserveWhiteSpace = true;
        $previous = libxml_use_internal_errors(true);
        try {
            $ok = $doc->loadXML($source, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        return $ok && $doc->documentElement !== null ? $doc : null;
    }

    /** HTML's named entities as numbers, which XML reads without a DTD. */
    private static function numericEntities(string $source): string
    {
        return (string) preg_replace_callback('/&([A-Za-z][A-Za-z0-9]{1,31});/', static function (array $match): string {
            if (in_array($match[1], ['amp', 'lt', 'gt', 'quot', 'apos'], true)) {
                return $match[0];
            }
            $char = html_entity_decode($match[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return $char === $match[0] ? $match[0] : implode('', array_map(static fn (int $code): string => '&#' . $code . ';', mb_str_split($char) === [] ? [] : array_map('mb_ord', mb_str_split($char))));
        }, $source);
    }

    /** @return list<string> $text split at $separator outside quotes and parentheses */
    private static function split(string $text, string $separator): array
    {
        $parts = [];
        $depth = 0;
        $quote = null;
        $start = 0;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    $quote = null;
                }
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($char === $separator && $depth === 0) {
                $parts[] = substr($text, $start, $i - $start);
                $start = $i + 1;
            }
        }
        $parts[] = substr($text, $start);
        return $parts;
    }

    /** @return array{0: int, 1: string}|null the next of $chars outside comments, quotes and parentheses */
    private static function next(string $css, int $from, array $chars): ?array
    {
        $length = strlen($css);
        $quote = null;
        $depth = 0;
        for ($i = $from; $i < $length; $i++) {
            $char = $css[$i];
            if ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($char === '/' && ($css[$i + 1] ?? '') === '*') {
                $end = strpos($css, '*/', $i + 2);
                $i = $end === false ? $length : $end + 1;
                continue;
            }
            if ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($depth === 0 && in_array($char, $chars, true)) {
                return [$i, $char];
            }
        }
        return null;
    }

    private static function matchingBrace(string $css, int $open): int
    {
        $depth = 0;
        $length = strlen($css);
        for ($i = $open; $i < $length; $i++) {
            $found = self::next($css, $i, ['{', '}']);
            if ($found === null) {
                return $length;
            }
            [$i, $char] = $found;
            $depth += $char === '{' ? 1 : -1;
            if ($depth === 0) {
                return $i;
            }
        }
        return $length;
    }
}

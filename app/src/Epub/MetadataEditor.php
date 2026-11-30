<?php

declare(strict_types=1);

namespace Foliore\Epub;

/**
 * Writes the library's metadata into an OPF package document without breaking
 * identifiers, refinements or EPUB 2 compatibility. Port of the app's
 * EpubMetadataEditor.kt (which uses jsoup), on PHP's DOM.
 */
final class MetadataEditor
{
    public const DC = 'http://purl.org/dc/elements/1.1/';

    /**
     * @param array{title: string, authors: list<string>, language: ?string, publisher: ?string, publishedDate: ?string, description: ?string} $metadata
     */
    public static function update(string $opfXml, array $metadata, string $coverItemId, string $coverHref, bool $needsCoverItem, string $modifiedAt): string
    {
        $document = new \DOMDocument();
        $document->preserveWhiteSpace = true;
        $document->formatOutput = false;
        $document->recover = true;
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $document->loadXML($opfXml, LIBXML_NONET | LIBXML_PARSEHUGE);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $package = $loaded ? self::firstByLocalName($document, 'package') : null;
        $meta = $package === null ? null : self::child($package, 'metadata');
        if ($package === null || $meta === null) {
            throw new EpubError('opf_unreadable');
        }
        $epub3 = str_starts_with($package->getAttribute('version'), '3');
        $meta->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:dc', self::DC);

        $removedIds = [];
        $remove = static function (\DOMElement $element) use (&$removedIds): void {
            if ($element->getAttribute('id') !== '') {
                $removedIds[] = $element->getAttribute('id');
            }
            $element->parentNode?->removeChild($element);
        };
        $entries = static fn (string $name): array => array_values(array_filter(
            self::children($meta),
            static fn (\DOMElement $element): bool => $element->localName === $name,
        ));
        $single = static function (string $name, ?string $value) use ($entries, $remove, $meta, $document): void {
            $existing = $entries($name);
            if ($value === null || trim($value) === '') {
                foreach ($existing as $element) {
                    $remove($element);
                }
                return;
            }
            $target = $existing[0] ?? $meta->appendChild($document->createElementNS(self::DC, 'dc:' . $name));
            if (self::text($target) !== $value && $target->getAttribute('id') !== '') {
                // A sort key for the previous title no longer describes its replacement.
                foreach (self::children($meta) as $child) {
                    if ($child->getAttribute('refines') === '#' . $target->getAttribute('id') && $child->getAttribute('property') === 'file-as') {
                        $remove($child);
                    }
                }
            }
            $target->textContent = $value;
        };

        $single('title', $metadata['title']);
        $authors = $entries('creator');
        $names = $metadata['authors'] === [] ? [$metadata['title']] : $metadata['authors'];
        foreach ($names as $author) {
            $found = null;
            foreach ($authors as $index => $element) {
                if (self::text($element) === $author) {
                    $found = $element;
                    unset($authors[$index]);
                    break;
                }
            }
            if ($found !== null) {
                $meta->appendChild($found);
            } else {
                $creator = $document->createElementNS(self::DC, 'dc:creator');
                $creator->textContent = $author;
                $meta->appendChild($creator);
            }
        }
        foreach ($authors as $element) {
            $remove($element);
        }
        $single('language', $metadata['language'] ?? 'und');
        $single('publisher', $metadata['publisher']);
        $single('date', $metadata['publishedDate']);
        $single('description', $metadata['description']);

        // Refinements can themselves be refined; remove the entire orphaned chain.
        do {
            $orphaned = array_filter(
                self::children($meta),
                static fn (\DOMElement $element): bool => $element->hasAttribute('refines')
                    && in_array(ltrim($element->getAttribute('refines'), '#'), $removedIds, true),
            );
            foreach ($orphaned as $element) {
                $remove($element);
            }
        } while ($orphaned !== []);

        if ($epub3) {
            $existing = array_values(array_filter(self::children($meta), static fn (\DOMElement $element): bool => $element->getAttribute('property') === 'dcterms:modified'));
            $modified = $existing[0] ?? null;
            if ($modified === null) {
                $modified = self::appendOpfElement($document, $meta, 'meta');
                $modified->setAttribute('property', 'dcterms:modified');
            }
            $modified->textContent = $modifiedAt;
            foreach (array_slice($existing, 1) as $extra) {
                $extra->parentNode?->removeChild($extra);
            }
        }

        if ($needsCoverItem) {
            $manifest = self::child($package, 'manifest');
            if ($manifest === null) {
                throw new EpubError('opf_unreadable');
            }
            $ids = [];
            foreach ($document->getElementsByTagName('*') as $element) {
                $ids[$element->getAttribute('id')] = true;
            }
            $id = $coverItemId;
            while (isset($ids[$id])) {
                $id .= '-cover';
            }
            $item = self::appendOpfElement($document, $manifest, 'item');
            $item->setAttribute('id', $id);
            $item->setAttribute('href', $coverHref);
            $item->setAttribute('media-type', 'image/jpeg');
            if ($epub3) {
                $item->setAttribute('properties', 'cover-image');
            }
            $cover = null;
            foreach (self::children($meta) as $child) {
                if ($child->localName === 'meta' && $child->getAttribute('name') === 'cover') {
                    $cover = $child;
                    break;
                }
            }
            if ($cover === null) {
                $cover = self::appendOpfElement($document, $meta, 'meta');
                $cover->setAttribute('name', 'cover');
            }
            $cover->setAttribute('content', $id);
        }

        $xml = $document->saveXML();
        if ($xml === false) {
            throw new EpubError('opf_unreadable');
        }
        return $xml;
    }

    private static function firstByLocalName(\DOMDocument $document, string $name): ?\DOMElement
    {
        foreach ($document->getElementsByTagName('*') as $element) {
            if ($element->localName === $name) {
                return $element;
            }
        }
        return null;
    }

    private static function child(\DOMElement $parent, string $name): ?\DOMElement
    {
        foreach (self::children($parent) as $element) {
            if ($element->localName === $name) {
                return $element;
            }
        }
        return null;
    }

    /** @return list<\DOMElement> */
    private static function children(\DOMElement $parent): array
    {
        $children = [];
        foreach ($parent->childNodes as $node) {
            if ($node instanceof \DOMElement) {
                $children[] = $node;
            }
        }
        return $children;
    }

    /** The element's text with whitespace collapsed, as jsoup's text() gives it. */
    private static function text(\DOMElement $element): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $element->textContent));
    }

    /** A new OPF element with the same prefix as its parent (opf:meta under opf:metadata). */
    private static function appendOpfElement(\DOMDocument $document, \DOMElement $parent, string $name): \DOMElement
    {
        $prefix = $parent->prefix;
        $qualified = $prefix === null || $prefix === '' ? $name : $prefix . ':' . $name;
        $element = $parent->namespaceURI === null
            ? $document->createElement($qualified)
            : $document->createElementNS($parent->namespaceURI, $qualified);
        $parent->appendChild($element);
        return $element;
    }
}

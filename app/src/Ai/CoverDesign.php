<?php

declare(strict_types=1);

namespace Foliore\Ai;

/**
 * What every AI cover is asked to be: the work of a first-rate cover
 * designer, with type that carries the design, an image built from what the
 * book is about, nothing commonplace, and one visual system across a series.
 * The person steers it with style tags, which mix, and a note of their own.
 */
final class CoverDesign
{
    public const INSTRUCTIONS = <<<'TEXT'
        You are the best book-cover designer in the world. Design one finished front cover for this book: a flat, print-ready cover filling the whole image, not a mock-up, not a 3D book, no spine, no frame around it.
        Typography is at the heart of the design. Choose type with real character that fits the book's period, genre and voice, and compose it with intent: scale, weight, spacing, placement and its play with the image. Set the title and the author's name exactly as given, spelled correctly; no other words, and no small or unreadable text.
        Make it thematically coherent with the book: build the image from the research brief (setting, period, tone, motifs, symbols), with an idea from the book's world rather than a literal scene.
        Avoid the commonplace at all costs. No stock-photo look, no generic genre clichés (a lone figure seen from behind, a glowing sword, a dramatic sunset, a castle in the clouds, a couple about to kiss) unless they are reinvented, and no glossy, airbrushed AI look. Surprise with an unexpected but fitting concept, an interesting graphic technique and a distinctive palette.
        No spoilers: show nothing that gives away the ending, twists or late events of the story.
        TEXT;

    public const SERIES = <<<'TEXT'
        This cover is one volume of a series. The covers of a series share one visual system: the same typography and placement of title and author, the same grid, the same palette logic, the same technique and a recurring graphic element, so they are recognisable as a set on a shelf. Each volume gets its own motif from its own story. The volume can be identified by its number or by a graphic element (a numeral, a count of marks, a symbol or colour that changes from book to book); it does not have to be written.
        TEXT;

    /** The style tags the person can mix, as the image model reads them. */
    public const TAGS = [
        'classic' => 'classic, timeless literary design with refined serif typography',
        'retro' => 'retro, mid-century print look with period typefaces and a few flat ink colours',
        'typographic' => 'typographic, the lettering itself is the main image',
        'minimal' => 'minimalist, one strong idea and generous empty space',
        'illustrated' => 'hand-made illustration, such as ink, gouache or pencil',
        'photographic' => 'art-directed photography or photographic montage',
        'painterly' => 'painterly, fine-art painting with visible brushwork',
        'collage' => 'collage of cut paper, found images and textures',
        'modernist' => 'modernist, Swiss-style grid, geometric shapes and bold sans-serif type',
        'artdeco' => 'Art Deco, symmetry, ornament and metallic accents',
        'pulp' => 'vintage pulp paperback, bold painted illustration and punchy colours',
        'gothic' => 'gothic, dark and ornate with engraved textures',
        'printmaking' => 'printmaking, woodcut, linocut or etching textures in limited colours',
        'surreal' => 'surreal, dreamlike juxtapositions',
        'abstract' => 'abstract shapes and fields of colour',
        'playful' => 'playful and whimsical',
    ];
    public const MAX_NOTES = 1000;
    public const MAX_BRIEF = 4000;

    /**
     * The versions of one cover, or the sets of a series, drawn at the same
     * time: each from its own kind of idea, and with no style tags, its own
     * family of techniques, so they differ from each other. The page names
     * them by key and takes turns through them.
     */
    public const VERSIONS = [
        'symbol' => ['one central symbol or object from the book\'s world, given an unexpected treatment', 'a flat, graphic technique with a few bold colours'],
        'lettering' => ['the lettering itself: the title shaped by, or woven into, an element of the book\'s world', 'a typographic or hand-lettered technique'],
        'place' => ['a place or atmosphere of the book, seen from an unexpected angle, distance or scale', 'painterly or art-directed photographic image-making'],
        'pattern' => ['a pattern, texture or abstract composition made from the book\'s motifs', 'printmaking or collage textures'],
        'metaphor' => ['two motifs of the book fused into one clever image, a visual metaphor', 'a hand-made illustration technique'],
        'detail' => ['a fragment or close-up detail that suggests the story without showing it', 'a clean modernist graphic technique'],
    ];
    /** How many versions, or series sets, one request of the page asks for at most. */
    public const MAX_VERSIONS = 4;

    /** Instructions for the research that comes before the drawing. */
    public const BRIEF_INSTRUCTIONS = <<<'TEXT'
        You research a book on the web for the designer who will draw its cover. Search for this book: the publisher's and author's pages, reviews, library and bookseller records, interviews.
        Return only JSON matching the schema. brief is written in English, 6 to 10 short lines:
        - genre and subgenre, and the readership;
        - setting: place, period, world;
        - tone and mood;
        - the motifs, objects, symbols, landscapes and colours of the book's world that a cover could build on, spoiler-free;
        - the main characters only by role, never by fate;
        - how covers of this book and its genre usually look, so the designer can avoid the commonplace;
        - a typographic direction that fits the book.
        Never mention the ending, twists, deaths, secret identities or late events. If the web has nothing on this book, work from its metadata and say less rather than invent.
        TEXT;

    /**
     * The tags' descriptions for the image prompt, for the known keys given.
     *
     * @return list<string>
     */
    public static function tags(mixed $keys): array
    {
        $chosen = [];
        foreach (is_array($keys) ? $keys : [] as $key) {
            if (is_string($key) && isset(self::TAGS[$key]) && !in_array(self::TAGS[$key], $chosen, true)) {
                $chosen[] = self::TAGS[$key];
            }
        }
        return $chosen;
    }

    /**
     * The lines the person's choices add to the image prompt: the research
     * brief, the mixed style tags and their own note.
     *
     * @param list<string> $tags as tags() gives them
     * @return list<string>
     */
    public static function direction(?string $brief, array $tags, ?string $notes): array
    {
        $lines = [];
        if ($brief !== null && trim($brief) !== '') {
            array_push($lines, '', 'Research brief about the book:', trim($brief));
        }
        if ($tags !== []) {
            array_push($lines, '', 'Style asked for, mixed into one coherent look: ' . implode('; ', $tags) . '.');
        }
        if ($notes !== null && trim($notes) !== '') {
            array_push($lines, '', 'Notes from the reader, which come first: ' . trim($notes));
        }
        return $lines;
    }

    /**
     * The direction of one version: its kind of idea, and its family of
     * techniques when the person chose no style; null for an unknown key.
     */
    public static function version(mixed $key, bool $styled): ?string
    {
        if (!is_string($key) || !isset(self::VERSIONS[$key])) {
            return null;
        }
        [$idea, $technique] = self::VERSIONS[$key];
        return 'an idea built on ' . $idea . ($styled ? ', in the style asked for.' : '; technique: ' . $technique . ', unless another suits this book much better.');
    }

    public static function briefSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => ['brief' => ['type' => 'string']],
            'required' => ['brief'],
        ];
    }
}

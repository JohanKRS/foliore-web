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
    /** How many covers of the library the person can choose as the series' look. */
    public const MAX_REFERENCES = 4;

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
     * What the plan of a set makes of the covers the reader chose from the
     * library as the series' look (attached in this order): the only time a
     * cover from the library is shown to the AI.
     *
     * @param list<array{title: string, seriesIndex: ?float}> $references
     */
    public static function planReferences(array $references): string
    {
        return "The attached images are covers the reader already has for other books of this series, chosen as the look every new cover must keep, in this order:\n"
            . self::referenceList($references)
            . "Base the plan on them instead of inventing a system. Read them closely and write in concept, typography, layout, palette, technique, recurringElement and volumeMark exactly what they show: "
            . "the typefaces, weights, case, sizes, colours and places of the title, the author's name, the series' name and the volume mark; the grid and margins; the colours; the image-making technique and its finish; the element they repeat; and how each volume is numbered or marked. "
            . "Continue their numbering for the new books, in the same style, from each book's number in the series, and set the same kinds of words they show (the series' name, for example) and no others. "
            . "The direction, the style asked for and the notes only shape each new cover's motif, within that system.\n";
    }

    /**
     * What the image model makes of the covers the reader chose from the
     * library, attached to the request in this order.
     *
     * @param list<array{title: string, seriesIndex: ?float}> $references
     */
    public static function drawReferences(array $references): string
    {
        return "\nThe attached images are covers the reader already has for other books of this series, chosen as the look this cover must keep:\n"
            . self::referenceList($references)
            . "Draw this book's cover as one more volume of that series: set its words in exactly the same typefaces, weights, sizes, case, letter-spacing, colours and places as the attached covers' words; "
            . 'keep the same layout grid, palette, illustration technique, recurring graphic element, framing and level of detail; '
            . "mark the volume as they do, continuing their numbering with this book's own number, and show the same kinds of words they show and no others. "
            . "Change only the motif, so it fits this book's own story, and the words. Do not copy any attached cover's title or image.\n";
    }

    /** @param list<array{title: string, seriesIndex: ?float}> $references */
    private static function referenceList(array $references): string
    {
        $lines = '';
        foreach (array_values($references) as $index => $reference) {
            $number = $reference['seriesIndex'] ?? null;
            $lines .= ($index + 1) . '. ' . $reference['title']
                . ($number === null ? '' : ' (#' . rtrim(rtrim(number_format((float) $number, 2, '.', ''), '0'), '.') . ')') . "\n";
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

    /** Instructions for the plan of a set's covers, made before any of them is drawn. */
    public const PLAN_INSTRUCTIONS = <<<'TEXT'
        You are the art director of a book series' covers. Before any cover is drawn, plan one visual system for this set, and each cover's words and motif, so that every cover is unmistakably part of the same set. Follow the direction, the style asked for and the reader's notes, and build on the research about each book.
        Return only JSON matching the schema. Write in English, except the words set on the covers:
        - concept: the set's shared idea.
        - typography: the exact treatment of every text element, the same on every cover: for the title, the subtitle line, the author's name and the volume mark, the typeface (name a real typeface or describe it precisely), weight, case, letter-spacing, size relative to the cover, colour and position; and how a title with a number, a colon or two parts is split into lines. Describe it so precisely that two illustrators would set identical lettering.
        - layout: the grid: where the type sits, where the image sits, the margins and the framing.
        - palette: three to five colours with hex codes and what each is used for; say which one, if any, changes from volume to volume.
        - technique: the image-making technique and its finish.
        - recurringElement: the graphic element every cover repeats.
        - volumeMark: how each volume is told apart (a written number, a count of marks, a symbol or a colour), or "none".
        - covers: one entry per book, in the order given, with its bookId; the exact words set on it (titleText, subtitleText, authorText, volumeText; an empty string where there are none), keeping each book's spelling and splitting every title the same way; and motif: its own image, from its own story and spoiler-free, composed the same way as the others.
        Only the words, the motif and the volume mark change from cover to cover; the type treatment, its sizes and places, the grid, the technique and the recurring element do not.
        TEXT;
    public const MAX_PLAN_FIELD = 1500;

    /**
     * A plan as the page sends it back with each cover, with only the
     * fields it may have and each text cut to size; null when it is not one.
     *
     * @return array{concept: string, typography: string, layout: string, palette: string, technique: string, recurringElement: string, volumeMark: string,
     *     covers: list<array{bookId: string, titleText: string, subtitleText: string, authorText: string, volumeText: string, motif: string}>}|null
     */
    public static function plan(mixed $plan): ?array
    {
        if (!is_array($plan) || !is_array($plan['covers'] ?? null)) {
            return null;
        }
        $text = static fn (mixed $value): string => is_string($value) ? trim(mb_substr($value, 0, self::MAX_PLAN_FIELD)) : '';
        $clean = [];
        foreach (['concept', 'typography', 'layout', 'palette', 'technique', 'recurringElement', 'volumeMark'] as $field) {
            $clean[$field] = $text($plan[$field] ?? null);
        }
        if ($clean['typography'] === '') {
            return null;
        }
        $clean['covers'] = [];
        foreach (array_slice(array_values($plan['covers']), 0, 40) as $cover) {
            if (!is_array($cover) || !is_string($cover['bookId'] ?? null)) {
                continue;
            }
            $entry = ['bookId' => mb_substr($cover['bookId'], 0, 64)];
            foreach (['titleText', 'subtitleText', 'authorText', 'volumeText', 'motif'] as $field) {
                $entry[$field] = $text($cover[$field] ?? null);
            }
            $clean['covers'][] = $entry;
        }
        return $clean;
    }

    /**
     * What the image prompt says of the set's plan, and of this book's cover
     * in it.
     *
     * @param array<string, mixed> $plan as plan() gives it
     * @return list<string>
     */
    public static function planLines(array $plan, string $bookId): array
    {
        $lines = ['', 'The plan of this set\'s covers, made before any of them was drawn; every cover follows it exactly:',
            'Concept: ' . $plan['concept'],
            'Typography, identical on every cover: ' . $plan['typography'],
            'Layout: ' . $plan['layout'],
            'Palette: ' . $plan['palette'],
            'Technique: ' . $plan['technique'],
            'Recurring element: ' . $plan['recurringElement'],
            'Volume mark: ' . $plan['volumeMark'],
        ];
        foreach ($plan['covers'] as $cover) {
            if ($cover['bookId'] === $bookId) {
                array_push($lines, '', 'This cover, exactly as planned:',
                    'Title as set: ' . $cover['titleText'],
                    'Subtitle line: ' . ($cover['subtitleText'] !== '' ? $cover['subtitleText'] : '(none)'),
                    'Author line: ' . $cover['authorText'],
                    'Volume mark: ' . ($cover['volumeText'] !== '' ? $cover['volumeText'] : '(none)'),
                    'Motif: ' . $cover['motif']);
            }
        }
        return $lines;
    }

    public static function planSchema(): array
    {
        $strings = static fn (array $names): array => array_fill_keys($names, ['type' => 'string']);
        $cover = ['bookId', 'titleText', 'subtitleText', 'authorText', 'volumeText', 'motif'];
        $fields = ['concept', 'typography', 'layout', 'palette', 'technique', 'recurringElement', 'volumeMark'];
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => $strings($fields) + ['covers' => ['type' => 'array', 'items' => [
                'type' => 'object', 'additionalProperties' => false, 'properties' => $strings($cover), 'required' => $cover,
            ]]],
            'required' => [...$fields, 'covers'],
        ];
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

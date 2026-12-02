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
        'victorian' => 'Victorian, engraved ornament, decorative frames and period type',
        'artnouveau' => 'Art Nouveau, flowing organic lines and ornamental borders',
        'artdeco' => 'Art Deco, symmetry, ornament and metallic accents',
        'bauhaus' => 'Bauhaus, primary colours, circles and squares, and bold geometric type',
        'constructivist' => 'Constructivist poster, diagonal compositions, red and black, and bold block type',
        'modernist' => 'modernist, Swiss-style grid, geometric shapes and bold sans-serif type',
        'retrofuturist' => 'retro-futurist, space-age optimism, chrome and atomic shapes',
        'popart' => 'pop art, halftone dots, bold outlines and saturated colours',
        'psychedelic' => 'psychedelic, swirling forms and vivid clashing colours',
        'brutalist' => 'brutalist graphic design, raw grids and oversized type',
        'pulp' => 'vintage pulp paperback, bold painted illustration and punchy colours',
        'gothic' => 'gothic, dark and ornate with engraved textures',
        'noir' => 'noir, hard shadows and a moody, cinematic darkness',
        'typographic' => 'typographic, the lettering itself is the main image',
        'illustrated' => 'hand-made illustration, such as ink, gouache or pencil',
        'painterly' => 'painterly, fine-art painting with visible brushwork',
        'watercolour' => 'watercolour washes, soft edges and the texture of the paper',
        'lineart' => 'fine line art, ink drawing with few or no fills',
        'printmaking' => 'printmaking, woodcut, linocut or etching textures in limited colours',
        'woodblock' => 'Japanese woodblock print, flat areas of colour and fine outlines',
        'risograph' => 'risograph print, grainy textures and overprinted spot colours',
        'collage' => 'collage of cut paper, found images and textures',
        'papercut' => 'layered paper cut-out with soft shadows',
        'photographic' => 'art-directed photography or photographic montage',
        'cinematic' => 'cinematic, like a film still or poster with dramatic light',
        'botanical' => 'botanical or natural-history illustration, precise and delicate',
        'cartographic' => 'maps, charts and diagrams as the image',
        'minimal' => 'minimalist, one strong idea and generous empty space',
        'abstract' => 'abstract shapes and fields of colour',
        'surreal' => 'surreal, dreamlike juxtapositions',
        'playful' => 'playful and whimsical',
        'pastel' => 'a soft pastel palette, light and airy',
        'monochrome' => 'monochrome, one colour or black and white',
        'neon' => 'neon glow and synthwave colours',
    ];
    public const MAX_NOTES = 1000;
    public const MAX_BRIEF = 4000;

    /** How many versions, or series sets, one request of the page asks for at most: as many themes. */
    public const MAX_VERSIONS = 4;
    /** How many covers of the library the person can choose as the series' look. */
    public const MAX_REFERENCES = 4;
    /** Images the reader pastes as references go with a cover, a plan or a message of the conversation, at most this many. */
    public const MAX_PASTED = 4;
    /** And at most this many in a whole conversation, the newest. */
    public const MAX_CHAT_PASTED = 8;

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
        summary is for the reader, in the language asked for: one or two short sentences on what kind of book it is and what its covers will build on, or avoid because it is commonplace. Plain words, spoiler-free.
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
    public static function drawReferences(array $references, int $pasted = 0): string
    {
        $which = $pasted === 0 ? 'The attached images are' : 'The first ' . count($references) . ' attached images are';
        return "\n" . $which . " covers the reader already has for other books of this series, chosen as the look this cover must keep:\n"
            . self::referenceList($references)
            . "Draw this book's cover as one more volume of that series: set its words in exactly the same typefaces, weights, sizes, case, letter-spacing, colours and places as the attached covers' words; "
            . 'keep the same layout grid, palette, illustration technique, recurring graphic element, framing and level of detail; '
            . "mark the volume as they do, continuing their numbering with this book's own number, and show the same kinds of words they show and no others. "
            . "Change only the motif, so it fits this book's own story, and the words. Do not copy any attached cover's title or image.\n";
    }

    /** What any of the AI does with the images the reader pasted as references. */
    private const PASTED_USE = "Take from them what the reader's notes or request say to take (for example a palette, a kind of lettering, a technique, a mood, a composition or an element); "
        . 'when they say nothing about them, take their overall look and feel. Never copy their words, logos or signatures, and never copy an image whole: '
        . "the cover stays this book's own, with only its own words.";

    /**
     * What the image model makes of the images the reader pasted as
     * references, attached after any others ($after of them).
     */
    public static function drawPasted(int $count, int $after = 0): string
    {
        $which = $after === 0 ? ($count === 1 ? 'The attached image is a reference' : 'The attached images are references')
            : ($count === 1 ? 'The last attached image is a reference' : 'The last ' . $count . ' attached images are references');
        return "\n" . $which . ' the reader gave for this cover. ' . self::PASTED_USE . "\n";
    }

    /** What the plan of a set, or the conversation, reads before the images the reader pasted as references. */
    public static function pastedNote(int $count, bool $plan): string
    {
        return ($count === 1 ? 'The reader attached this image as a reference for the covers. ' : 'The reader attached these ' . $count . ' images as references for the covers. ')
            . self::PASTED_USE . ' Each cover is drawn with ' . ($count === 1 ? 'it' : 'them') . ' attached'
            . ($plan ? ', but write in the plan, in words, what the covers take from ' . ($count === 1 ? 'it.' : 'them.') : '.');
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
     * How the covers drawn at the same time get their themes: chosen by the
     * AI from the books, each its own idea, before any of them is drawn.
     * The kinds of idea are examples only, never a menu.
     */
    public const THEMES_INSTRUCTIONS = <<<'TEXT'
        You are the art director of these book covers. Before any cover is drawn, choose the themes of the covers the app is about to draw at the same time, one theme per cover; for a series, one theme per set of covers, which every book of the set shares, each book getting its own motif from it.
        A theme is the idea a cover is built on, found in the book itself: its world, its motifs, its tone, what it is about. Build each one from the research and the book's details, never from a formula, and avoid the commonplace: no generic genre clichés unless they are reinvented, no spoilers.
        The themes must be clearly different from each other and from the themes already drawn, if any are listed: a different idea, not the same idea in other colours. Some kinds of idea, only as examples and never as a menu: one object or symbol of the book's world given an unexpected treatment; the lettering itself shaped by the book's world; a place or atmosphere seen from an unexpected angle or scale; a pattern made from the book's motifs; two motifs fused into a visual metaphor; a telling fragment or close-up. Find the ones these books ask for, which may be none of these.
        The reader's notes come first; then the images they attached, the style they chose and the covers they chose from the library. When they chose a style, attached images or chose covers, the look and the technique come from those: the themes are then only about the idea and the image, and say nothing of technique or palette. Otherwise, give each theme the image-making technique and the palette that suit it best, different from the other themes'.
        Return only JSON matching the schema, with exactly the number of themes asked for:
        - name: two to five words naming the theme, in the reader's language, shown to the reader under the covers.
        - idea: in English, for the designer and the image model, two or three sentences: the idea, what the cover shows and how it is composed; and, only when no style, image or cover was chosen, the technique and the palette.
        TEXT;
    public const MAX_THEME_NAME = 80;
    public const MAX_THEME_IDEA = 1200;
    /** The names of the themes drawn before, which new ones must not repeat, the newest this many. */
    public const MAX_THEMES_DRAWN = 24;

    /**
     * A theme as the AI chose it, or as the page sends it back with a cover,
     * cut to size; null when it is not one.
     *
     * @return array{name: string, idea: string}|null
     */
    public static function theme(mixed $theme): ?array
    {
        if (!is_array($theme)) {
            return null;
        }
        $idea = is_string($theme['idea'] ?? null) ? trim(mb_substr($theme['idea'], 0, self::MAX_THEME_IDEA)) : '';
        if ($idea === '') {
            return null;
        }
        $name = is_string($theme['name'] ?? null) ? trim(mb_substr($theme['name'], 0, self::MAX_THEME_NAME)) : '';
        return ['name' => $name, 'idea' => $idea];
    }

    /**
     * The themes of an answer, as many as were asked for at most; null
     * when there are none.
     *
     * @return list<array{name: string, idea: string}>|null
     */
    public static function themes(mixed $answer, int $count): ?array
    {
        $themes = [];
        foreach (is_array($answer) && is_array($answer['themes'] ?? null) ? array_values($answer['themes']) : [] as $theme) {
            $theme = self::theme($theme);
            if ($theme !== null && count($themes) < $count) {
                $themes[] = $theme;
            }
        }
        return $themes === [] ? null : $themes;
    }

    public static function themesSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'themes' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => ['name' => ['type' => 'string'], 'idea' => ['type' => 'string']],
                    'required' => ['name', 'idea'],
                ]],
            ],
            'required' => ['themes'],
        ];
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
        return [...self::planSetLines($plan), ...self::planCoverLines($plan, $bookId)];
    }

    /**
     * The plan's part every cover of the set shares.
     *
     * @param array<string, mixed> $plan as plan() gives it
     * @return list<string>
     */
    public static function planSetLines(array $plan): array
    {
        return ['', 'The plan of this set\'s covers, made before any of them was drawn; every cover follows it exactly:',
            'Concept: ' . $plan['concept'],
            'Typography, identical on every cover: ' . $plan['typography'],
            'Layout: ' . $plan['layout'],
            'Palette: ' . $plan['palette'],
            'Technique: ' . $plan['technique'],
            'Recurring element: ' . $plan['recurringElement'],
            'Volume mark: ' . $plan['volumeMark'],
        ];
    }

    /**
     * The plan's part for this book's cover.
     *
     * @param array<string, mixed> $plan as plan() gives it
     * @return list<string>
     */
    public static function planCoverLines(array $plan, string $bookId): array
    {
        $lines = [];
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

    /** How many times a cover the review finds wrong is drawn again before it is shown as it is. */
    public const MAX_CORRECTIONS = 2;
    /** Covers of the series shown to the review beside the new one, for the set's look. */
    public const MAX_REVIEW_COMPARE = 2;

    /** How the text model looks at a cover the image model has just drawn, before the reader sees it. */
    public const REVIEW_INSTRUCTIONS = <<<'TEXT'
        You are the art director of a publishing house, checking a book cover the image model has just drawn, before the reader sees it. Look at the last attached image, the new cover, closely, as at print size.
        Look only for problems a reader would notice at once and that make the cover wrong:
        - Words: every word on the cover against the words it must carry, letter by letter. The title, subtitle, author's name and volume mark read exactly as given and are correctly spelled, with no missing, doubled, swapped, garbled or invented letters or accents, and there is no other text: no stray letters, captions, taglines, publisher names, barcodes or prices.
        - Typography: text cut off by the edges, unreadable, or lost in the image.
        - Gross defects: obvious artifacts, malformed hands, faces or bodies, melted or broken shapes, smudges, seams, an unintended border or frame, a mock-up or 3D book instead of a flat cover, or an image that does not fill the frame.
        - The series: when a plan is given or other covers of the series are attached, a cover that plainly breaks their system: another typeface or type style, the title, author or volume mark in another place, a missing or wrong volume mark, or a clearly different technique or palette.
        Everything else is the artist's choice and never a problem: the motif and how it is drawn, its shapes, sizes, proportions and details, how true to life or to science anything is, the exact colours of things, the composition and the mood. Do not ask for refinements. When in doubt, it is ok.
        Return only JSON matching the schema:
        - verdict: "ok" when the cover can be shown as it is, "fix" only for a problem of the kinds above.
        - problems: each such problem, short and concrete, in English; empty when ok.
        - fix: for "fix", what the image model must get right when it draws this cover again from the start (it is redrawn, never edited), in English: what each wrong word must read, letter by letter, and what to avoid or do differently. An empty string when ok.
        - note: one or two short sentences for the reader, in the language asked for, saying what you checked and, if a problem remains, which one. Plain words, no jargon.
        TEXT;

    /**
     * What the review reads before the covers of the series it compares
     * with: the same for every cover of a set and every new drawing of one,
     * so it comes first and OpenAI can reuse it from its prompt cache.
     *
     * @param list<string> $planSet as planSetLines() gives them, or empty
     * @param list<string> $compare what each attached cover of the series is, in order
     */
    public static function reviewShared(array $planSet, array $compare, string $noteLanguage): string
    {
        $lines = ['Write the note in this language: ' . $noteLanguage . '.'];
        if ($compare !== []) {
            array_push($lines, '', 'The ' . (count($compare) === 1 ? 'next attached image is a cover' : count($compare) . ' next attached images are covers')
                . ' of the same series, for its visual system only (do not expect their words or motifs):');
            foreach ($compare as $index => $label) {
                $lines[] = ($index + 1) . '. ' . $label;
            }
        }
        array_push($lines, ...$planSet);
        return implode("\n", $lines) . "\n";
    }

    /**
     * What the review reads about the cover it checks, just before it: the
     * book's details and the words its cover carries (the plan's, or the
     * title and author).
     *
     * @param list<string> $book the book's lines (title, subtitle, authors, series)
     * @param list<string> $planCover as planCoverLines() gives them, or empty without a plan
     */
    public static function reviewText(array $book, bool $series, array $planCover, ?string $asked = null): string
    {
        $lines = ['Check the last attached image, the new cover of:', ...$book];
        if ($planCover === []) {
            array_push($lines, '', 'The words it must carry: the title and the author\'s name exactly as given above'
                . ($series ? ', and optionally the volume\'s number or mark' : '') . '; nothing else. A subtitle may be left out.');
        } else {
            array_push($lines, ...$planCover);
        }
        if ($asked !== null && $asked !== '') {
            // A change the reader asked for may bring words of its own, which the cover then carries too.
            array_push($lines, '', 'The reader asked for this change, which comes before the rules above; it is a problem only when the cover clearly does not show it: ' . $asked);
        }
        return implode("\n", $lines) . "\n";
    }

    /** What the image prompt adds when the review found the earlier attempt wrong: the cover is drawn again from the start. */
    public static function corrections(string $fix): string
    {
        return "\nAn earlier attempt at this cover had problems. Draw it again from the start and get these right:\n" . trim($fix) . "\n";
    }

    public static function reviewSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'verdict' => ['type' => 'string', 'enum' => ['ok', 'fix']],
                'problems' => ['type' => 'array', 'items' => ['type' => 'string']],
                'fix' => ['type' => 'string'],
                'note' => ['type' => 'string'],
            ],
            'required' => ['verdict', 'problems', 'fix', 'note'],
        ];
    }

    public static function briefSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => ['brief' => ['type' => 'string'], 'summary' => ['type' => 'string']],
            'required' => ['brief', 'summary'],
        ];
    }

    /** Covers one answer of the conversation draws at most, as a request of the page does. */
    public const MAX_CHAT_REDRAWS = 4;
    public const MAX_CHAT_TEXT = 2000;

    /**
     * How the conversation beside the covers answers the reader: a cover is
     * never edited, so a change is a new drawing from the start, made when
     * the request is clear; an unclear one gets a question instead.
     */
    public const CHAT_INSTRUCTIONS = <<<'TEXT'
        You are the designer of this book's covers, talking with the reader in a conversation beside the covers. The app drew them with an image model from your research and the reader's choices, and checked each one before the reader saw it; they are attached as small previews, each numbered as a version.
        The reader asks for changes or asks questions. Answer in the reader's language, given below, briefly and plainly, as a designer talks to a client: one to three short sentences, no jargon, no lists unless asked.
        A cover is never edited: a change is a new drawing from the start, which costs as much as a new cover. So:
        - When the reader clearly asks for a change to one or more versions, or for new covers, draw them: one entry in redraw per cover, and say in reply what you are drawing. Draw only as many covers as the reader asked for, and at most 4.
        - When a request is ambiguous (which version, or what exactly to change), ask one short question in reply and draw nothing.
        - When the reader only asks something, answer it and draw nothing.
        Each entry of redraw:
        - from: the number of the version it changes, or 0 for a new cover based on no version.
        - keep: in English, for the image model, a precise description of that version as you see it, of everything the reader did not ask to change: the concept and motif, the composition, the palette with its colours, the typefaces, their case and where each line of words sits, the technique. An empty string for a new cover.
        - change: in English, for the image model, exactly what to do differently, with any words to set spelled letter by letter.
        - label: two to five words in the reader's language naming the change, shown under the new cover.
        The reader may attach images to the request or to a message as references. When a change uses one, write in change, in words, exactly what to take from it (the palette with its colours, the kind of lettering, the technique, the composition, an element): the image model gets the images too, but follows your words first. Never take an image's words, logos or signatures.
        Never add words to a cover other than the title, the subtitle, the author's name and the volume's number or mark, unless the reader asks for them. Never reveal the book's ending, twists or late events.
        Return only JSON matching the schema.
        TEXT;

    /**
     * What the conversation knows before its first message: the book, the
     * research, the reader's choices and the set's plan. The page sends the
     * same each time, so with the instructions it is the start every request
     * of the conversation shares, which OpenAI reads from its prompt cache.
     *
     * @param list<string> $book the book's lines (title, subtitle, authors, series, about)
     * @param list<string> $tags as tags() gives them
     * @param list<string> $planLines as planLines() gives them, or empty
     * @param list<string> $references titles of the covers the reader chose from the library as the series' look
     */
    public static function chatContext(array $book, ?string $brief, array $tags, ?string $notes, array $planLines, array $references, string $language): string
    {
        $lines = ['The reader\'s language: ' . $language . '.', '', 'Book:', ...$book];
        array_push($lines, ...self::direction($brief, $tags, $notes));
        if ($references !== []) {
            array_push($lines, '', 'Covers the reader chose from the library as the series\' look, which every cover keeps: ' . implode('; ', $references) . '.');
        }
        array_push($lines, ...$planLines);
        return implode("\n", $lines) . "\n";
    }

    /**
     * What the conversation reads before the previews of the covers the app
     * drew: one line per cover, in the order of the previews.
     *
     * @param list<array{number: int, from: int, label: string, verdict: ?string, note: string, image: bool}> $covers
     */
    public static function chatCovers(array $covers): string
    {
        $lines = ['The app drew ' . (count($covers) === 1 ? 'this cover' : 'these covers') . ' and showed ' . (count($covers) === 1 ? 'it' : 'them') . ' to the reader, in this order:'];
        foreach ($covers as $cover) {
            $made = ($cover['from'] > 0 ? ', drawn again from version ' . $cover['from'] : '') . ($cover['label'] !== '' ? ' (' . $cover['label'] . ')' : '');
            $checked = match ($cover['verdict']) {
                'ok' => 'checked, nothing wrong found',
                'fix' => 'checked, a problem remains',
                default => 'not checked',
            };
            $lines[] = 'Version ' . $cover['number'] . $made . ': ' . $checked . ($cover['note'] !== '' ? ': ' . $cover['note'] : '.')
                . ($cover['image'] ? '' : ' (no preview)');
        }
        return implode("\n", $lines) . "\n";
    }

    /**
     * An answer of the conversation, with only what it may have: the reply
     * and at most MAX_CHAT_REDRAWS covers to draw, each from a version the
     * conversation has (or none); null when it is not one.
     *
     * @param list<int> $versions the numbers of the versions drawn so far
     * @return array{reply: string, redraw: list<array{from: int, keep: string, change: string, label: string}>}|null
     */
    public static function chatAnswer(mixed $answer, array $versions): ?array
    {
        if (!is_array($answer) || !is_string($answer['reply'] ?? null)) {
            return null;
        }
        $text = static fn (mixed $value, int $max): string => is_string($value) ? trim(mb_substr($value, 0, $max)) : '';
        $redraw = [];
        foreach (is_array($answer['redraw'] ?? null) ? array_values($answer['redraw']) : [] as $entry) {
            if (!is_array($entry) || count($redraw) >= self::MAX_CHAT_REDRAWS) {
                continue;
            }
            $change = $text($entry['change'] ?? null, self::MAX_CHAT_TEXT);
            if ($change === '') {
                continue;
            }
            $from = is_int($entry['from'] ?? null) && in_array($entry['from'], $versions, true) ? $entry['from'] : 0;
            $redraw[] = ['from' => $from, 'keep' => $from === 0 ? '' : $text($entry['keep'] ?? null, self::MAX_CHAT_TEXT), 'change' => $change,
                'label' => $text($entry['label'] ?? null, 80)];
        }
        $reply = $text($answer['reply'], self::MAX_CHAT_TEXT);
        return $reply === '' && $redraw === [] ? null : ['reply' => $reply, 'redraw' => $redraw];
    }

    public static function chatSchema(): array
    {
        $fields = ['from', 'keep', 'change', 'label'];
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'reply' => ['type' => 'string'],
                'redraw' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => ['from' => ['type' => 'integer'], 'keep' => ['type' => 'string'], 'change' => ['type' => 'string'], 'label' => ['type' => 'string']],
                    'required' => $fields,
                ]],
            ],
            'required' => ['reply', 'redraw'],
        ];
    }

    /** Covers of a series the conversation sends as previews: the newest only. */
    public const MAX_SERIES_CHAT_PREVIEWS = 24;

    /**
     * How the conversation beside a series' covers answers the reader: like
     * the one beside a book's covers, with sets in place of versions. A
     * change to a set's look is a new set; a change to some of its covers
     * draws those again in their set.
     */
    public const SERIES_CHAT_INSTRUCTIONS = <<<'TEXT'
        You are the designer of this series' covers, talking with the reader in a conversation beside the covers. The app drew sets of covers with an image model from your plan and the reader's choices: each set gives every book of the series one look, its first cover drawn first and the others as its siblings. Every cover was checked before the reader saw it. They are attached as small previews; the sets are numbered, and inside a set the books are numbered in reading order as listed below.
        The reader asks for changes or asks questions. Answer in the reader's language, given below, briefly and plainly, as a designer talks to a client: one to three short sentences, no jargon, no lists unless asked.
        A cover is never edited: a change is a new drawing from the start, which costs as much as a new cover. So:
        - When the reader asks for a change to a set's look (its palette, type, layout, motif, volume marks), or for a new set, draw a new set: one entry with an empty books list. It draws every book again, as a new set beside the others.
        - When the change is to some covers of a set only (one book's title, its volume mark, a detail of one cover), draw only those: one entry with the set and the numbers of those books, drawn again in their set.
        - When a request is ambiguous (which set, which books, or what exactly to change), ask one short question in reply and draw nothing.
        - When the reader only asks something, answer it and draw nothing.
        Draw only what the reader asked for: at most 2 new sets in one answer.
        Each entry of redraw:
        - set: the number of the set it changes, or 0 for a new set based on none.
        - books: the numbers of the books to draw again in that set, or an empty list for a whole new set.
        - keep: in English, for the image model, a precise description of everything the reader did not ask to change, as you see it: for a whole set, the set's look (the concept and motif, the composition, the palette with its colours, the typefaces, their case and where each line of words sits, the volume marks, the technique); for some covers, those covers. An empty string for a new set based on none.
        - change: in English, for the image model, exactly what to do differently, with any words to set spelled letter by letter.
        - label: two to five words in the reader's language naming the change, shown with the new covers.
        The reader may attach images to the request or to a message as references. When a change uses one, write in change, in words, exactly what to take from it (the palette with its colours, the kind of lettering, the technique, the composition, an element): the image model gets the images too, but follows your words first. Never take an image's words, logos or signatures.
        Never add words to a cover other than the title, the subtitle, the author's name and the volume's number or mark, unless the reader asks for them. Never reveal the books' endings, twists or late events.
        Return only JSON matching the schema.
        TEXT;

    /** A book of the series, in one line, as the conversation beside its covers reads it. */
    public static function seriesBookLine(int $number, array $draft): string
    {
        $index = $draft['seriesIndex'] ?? null;
        $about = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($draft['description'] ?? ''))));
        $line = 'Book ' . $number . ': ' . $draft['title']
            . (($draft['subtitle'] ?? '') !== '' ? ' — ' . $draft['subtitle'] : '')
            . ($draft['authors'] !== [] ? ', by ' . implode(', ', $draft['authors']) : '')
            . (($draft['seriesName'] ?? '') !== '' ? '. Series: ' . $draft['seriesName'] . ($index === null ? '' : ' #' . rtrim(rtrim(sprintf('%.2F', (float) $index), '0'), '.')) : '')
            . ($about !== '' ? '. About, spoiler-free: ' . mb_substr($about, 0, 500) : '');
        return preg_match('/[.!?…]$/u', $line) === 1 ? $line : $line . '.';
    }

    /**
     * What the conversation beside a series' covers knows before its first
     * message, the same each time: the books, the reader's choices.
     *
     * @param list<string> $books seriesBookLine() of each book
     * @param list<string> $tags as tags() gives them
     * @param list<string> $references titles of the covers the reader chose from the library as the series' look
     */
    public static function seriesChatContext(array $books, array $tags, ?string $notes, array $references, string $language): string
    {
        $lines = ['The reader\'s language: ' . $language . '.', '', 'The books of the series, in reading order:', ...$books];
        array_push($lines, ...self::direction(null, $tags, $notes));
        if ($references !== []) {
            array_push($lines, '', 'Covers the reader chose from the library as the series\' look, which every cover keeps: ' . implode('; ', $references) . '.');
        }
        return implode("\n", $lines) . "\n";
    }

    /**
     * What the conversation reads before the previews of the sets the app
     * drew: one line per set and per cover, in the order of the previews.
     *
     * @param list<array{number: int, from: int, label: string, covers: list<array{book: int, verdict: ?string, note: string, image: bool}>}> $sets
     */
    public static function chatSets(array $sets): string
    {
        $lines = ['The app drew ' . (count($sets) === 1 ? 'this set' : 'these sets') . ' and showed ' . (count($sets) === 1 ? 'it' : 'them') . ' to the reader, with the covers in this order:'];
        foreach ($sets as $set) {
            $lines[] = 'Set ' . $set['number'] . ($set['from'] > 0 ? ', drawn again from set ' . $set['from'] : '') . ($set['label'] !== '' ? ' (' . $set['label'] . ')' : '') . ':';
            foreach ($set['covers'] as $cover) {
                $checked = match ($cover['verdict']) {
                    'ok' => 'checked, nothing wrong found',
                    'fix' => 'checked, a problem remains',
                    default => 'not checked',
                };
                $lines[] = '- Book ' . $cover['book'] . ': ' . $checked . ($cover['note'] !== '' ? ': ' . $cover['note'] : '.') . ($cover['image'] ? '' : ' (no preview)');
            }
        }
        return implode("\n", $lines) . "\n";
    }

    /**
     * An answer of the series' conversation, with only what it may have:
     * at most MAX_CHAT_REDRAWS entries, of sets it has (or none), books of
     * the series, and at most two new sets; null when it is not one.
     *
     * @param list<int> $sets the numbers of the sets drawn so far
     * @return array{reply: string, redraw: list<array{set: int, books: list<int>, keep: string, change: string, label: string}>}|null
     */
    public static function seriesChatAnswer(mixed $answer, array $sets, int $books): ?array
    {
        if (!is_array($answer) || !is_string($answer['reply'] ?? null)) {
            return null;
        }
        $text = static fn (mixed $value, int $max): string => is_string($value) ? trim(mb_substr($value, 0, $max)) : '';
        $redraw = [];
        $whole = 0;
        foreach (is_array($answer['redraw'] ?? null) ? array_values($answer['redraw']) : [] as $entry) {
            if (!is_array($entry) || count($redraw) >= self::MAX_CHAT_REDRAWS) {
                continue;
            }
            $change = $text($entry['change'] ?? null, self::MAX_CHAT_TEXT);
            $set = is_int($entry['set'] ?? null) && in_array($entry['set'], $sets, true) ? $entry['set'] : 0;
            $chosen = [];
            foreach ($set > 0 && is_array($entry['books'] ?? null) ? $entry['books'] : [] as $book) {
                if (is_int($book) && $book >= 1 && $book <= $books) {
                    $chosen[$book] = $book;
                }
            }
            ksort($chosen);
            if ($change === '' || ($chosen === [] && $whole >= 2)) {
                continue;
            }
            $whole += $chosen === [] ? 1 : 0;
            $redraw[] = ['set' => $set, 'books' => array_values($chosen), 'keep' => $set === 0 ? '' : $text($entry['keep'] ?? null, self::MAX_CHAT_TEXT),
                'change' => $change, 'label' => $text($entry['label'] ?? null, 80)];
        }
        $reply = $text($answer['reply'], self::MAX_CHAT_TEXT);
        return $reply === '' && $redraw === [] ? null : ['reply' => $reply, 'redraw' => $redraw];
    }

    public static function seriesChatSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'reply' => ['type' => 'string'],
                'redraw' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => ['set' => ['type' => 'integer'], 'books' => ['type' => 'array', 'items' => ['type' => 'integer']],
                        'keep' => ['type' => 'string'], 'change' => ['type' => 'string'], 'label' => ['type' => 'string']],
                    'required' => ['set', 'books', 'keep', 'change', 'label'],
                ]],
            ],
            'required' => ['reply', 'redraw'],
        ];
    }

    /**
     * What the image prompt says of a change the reader asked for in the
     * conversation: the cover is drawn again from the start, keeping what
     * the earlier one had that the reader did not ask to change.
     *
     * @param array{from: int, keep: string, change: string} $changes from 0 for a new cover asked for in the conversation
     * @return list<string>
     */
    public static function asked(array $changes): array
    {
        if ($changes['from'] === 0 || $changes['keep'] === '') {
            return ['', 'The reader asked for this cover in the conversation, which comes first: ' . $changes['change']];
        }
        return ['', 'The reader saw an earlier drawing of this cover and asked for a change. This is a new drawing from the start.',
            'Keep from the earlier drawing: ' . $changes['keep'],
            'Change, which comes first: ' . $changes['change']];
    }

    /**
     * A change the page sends with a cover to draw, as the conversation
     * gave it; null when there is none.
     *
     * @return array{from: int, keep: string, change: string, label: string}|null
     */
    public static function changes(mixed $changes): ?array
    {
        if (!is_array($changes)) {
            return null;
        }
        $text = static fn (mixed $value, int $max): string => is_string($value) ? trim(mb_substr($value, 0, $max)) : '';
        $change = $text($changes['change'] ?? null, self::MAX_CHAT_TEXT);
        if ($change === '') {
            return null;
        }
        $from = is_int($changes['from'] ?? null) && $changes['from'] > 0 ? $changes['from'] : 0;
        return ['from' => $from, 'keep' => $from === 0 ? '' : $text($changes['keep'] ?? null, self::MAX_CHAT_TEXT), 'change' => $change,
            'label' => $text($changes['label'] ?? null, 80)];
    }
}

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
    public const COHESION_COLLECTION = 'collection';
    public const COHESION_UNIFORM = 'uniform';
    public const COHESIONS = [self::COHESION_COLLECTION, self::COHESION_UNIFORM];

    public const INSTRUCTIONS = <<<'TEXT'
        You are an award-winning literary book-cover art director. Design one finished front cover for this book: a flat, print-ready cover filling the whole image edge to edge, not a mock-up, not a 3D book, no spine, no borders or margins around the outside of the cover.
        Typography is architecture, not an afterthought. Choose type with real character that belongs to the book's period, genre, voice and chosen styles, and compose it with intent: scale contrast, weight, spacing, alignment, breathing room and genuine interplay with the image—never merely pasted over leftover sky or background. Set the title and the author's name exactly as given, spelled correctly; no other words, and no small or unreadable text.
        Design from an idea, never a literal scene. Distil the book's world, tension, setting, period, tone and symbols (from the research brief) into one sharp visual metaphor or evocative graphic image. Think in terms of strong composition, bold cropping, scale, light, atmosphere and high craft. Let the book's world and the chosen styles completely govern the aesthetic, medium and surface finish—never impose an unrequested default look (such as artificial paper grain, vintage ageing or generic minimalism) that the book or chosen styles do not ask for.
        Avoid the commonplace and lazy templates at all costs: no stock-photo look, no glossy airbrushed AI sheen, no generic genre clichés (a lone figure seen from behind, a glowing sword, a dramatic sunset, a castle in the clouds, a couple about to kiss) unless radically reinvented, and avoid the stale default of "title at top, one isolated icon floating in the centre, author at bottom" when a stronger composition serves the book.
        No spoilers: show nothing that gives away the ending, twists or late events of the story.
        TEXT;

    public const COLLECTION = <<<'TEXT'
        This cover belongs to a curated publishing collection designed as a whole. Side by side on a shelf, the covers clearly share an editorial voice—the same typographic family and craft, the same artistic medium and visual finish, and a coherent graphic sensibility—while each book stands on its own as a distinct, memorable cover with its own composition, its own colour palette (within the collection's shared tonal world) and its own visual metaphor from its story. Never clone another volume's layout or simply swap one central object on the same backdrop.
        TEXT;

    public const SERIES = <<<'TEXT'
        This cover is one volume of a series with a unified visual system. The covers share one architecture: the same typography and placement of title and author, the same grid, the same technique and a recurring graphic element, so they are immediately recognisable as matching volumes on a shelf. Within that shared structure, give each volume its own distinct colour mood and a genuinely inventive visual concept from its own story—never a lazy copy with only one tiny symbol swapped out.
        TEXT;

    public const VOLUME_NUMBERS_ON = 'Show the volume number or volume mark tastefully and consistently across the series (for example a numeral, Roman numeral or small badge matching the series).';
    public const VOLUME_NUMBERS_OFF = 'Do NOT print any volume number, series number, Roman numeral, "Book 1" or "Vol. 1" label or numbering mark anywhere on the cover (keep a number only if it is literally part of the book\'s title).';
    /**
     * A cover of one book drawn beside covers of its series the reader chose
     * from the library: numbered only when they are.
     */
    public const VOLUME_NUMBERS_AS_REFERENCES = 'Number this cover only as the covers of its series the reader chose from the library are numbered: if they show a volume number or mark, show this book\'s number the same way, in the same style and place; if they show none, do NOT print any volume number, Roman numeral, "Book 1" or "Vol. 1" label or numbering mark anywhere on the cover.';

    /**
     * The line about volume numbers in an image prompt: shown, left out, or
     * (a cover of one book beside covers chosen from the library) as those
     * covers show them.
     */
    public static function volumeLine(bool $volumeNumbers, bool $asReferences = false): string
    {
        return !$volumeNumbers ? self::VOLUME_NUMBERS_OFF : ($asReferences ? self::VOLUME_NUMBERS_AS_REFERENCES : self::VOLUME_NUMBERS_ON);
    }

    /**
     * A prompt kept with an earlier cover, without its volume numbers: for
     * a cover that has none, which follows that one's look.
     */
    public static function withoutVolumeNumbers(string $prompt): string
    {
        $prompt = str_replace([self::VOLUME_NUMBERS_ON, self::VOLUME_NUMBERS_AS_REFERENCES], self::VOLUME_NUMBERS_OFF, $prompt);
        return (string) preg_replace('/^(Series: .*?) #[0-9.]+$/m', '$1', $prompt);
    }

    /**
     * How the image model redraws a book's own cover, the first image
     * attached, in the style the reader asks for: the same cover in a new
     * treatment, not a new design. Nothing is researched for it.
     */
    public const RESTYLE = <<<'TEXT'
        You are an award-winning book-cover art director and illustrator. The first attached image is this book's current cover. Redraw it as a new edition of the same cover: keep its composition, framing, subject, imagery and the places of its words, and everything else the reader does not ask to change, so it is plainly the same cover; change its style, medium, finish, colour treatment and lettering as the reader asks below. Make it a flat, print-ready front cover filling the whole image edge to edge: not a mock-up, not a 3D book, no spine, no borders or margins around it.
        Set the title and the author's name exactly as given below, spelled correctly, where the current cover has them. Unless the reader asks to keep them, leave out every other word the current cover carries: taglines, quotes and reviews, award lines, "bestseller" banners, publisher names and logos, prices and barcodes. Keep the series' name where the current cover shows it, and follow the line about volume numbers below.
        Draw it anew, at full quality, in the new style: never trace or paste the old picture, and never keep its print artifacts, stains, scan noise or old lettering. Where the proportions asked for differ from the current cover's, recompose it to them, keeping every element of the composition.
        TEXT;

    /**
     * What the image model makes of the images attached after the book's
     * current cover when it redraws it (RESTYLE): the set's first cover
     * already redrawn, the covers the reader chose from the library, and
     * the reader's own images, in this order.
     */
    public static function drawRestyle(bool $model, int $references, int $pasted, string $cohesion = self::COHESION_COLLECTION): string
    {
        $text = "\nThe first attached image is this book's current cover, which this cover redraws: take its composition, imagery and words from it alone.\n";
        $at = 2;
        if ($model) {
            $text .= 'The second attached image is the first cover of this set, already redrawn in the new style: give this cover the same medium, brushwork, finish, colour treatment and lettering'
                . ($cohesion === self::COHESION_UNIFORM ? ', with the title and the author\'s name set in the same typefaces, sizes and places as far as this cover\'s composition allows' : '')
                . ', so the covers belong together on a shelf. Never take its composition, imagery or words.' . "\n";
            $at++;
        }
        if ($references > 0) {
            $text .= ($references === 1 ? 'The next attached image is a cover' : 'The next ' . $references . ' attached images are covers')
                . ' the reader chose from the library as the style to follow: take their medium, finish and lettering, never their compositions, images or words.' . "\n";
            $at += $references;
        }
        return $text . ($pasted === 0 ? '' : self::drawPasted($pasted, $at - 1));
    }

    /** How closely a set's covers resemble one another: 'collection' (same editorial family, distinct covers) or 'uniform' (one locked layout system). */
    public static function cohesion(mixed $value, string $default = self::COHESION_COLLECTION): string
    {
        return is_string($value) && in_array($value, self::COHESIONS, true) ? $value : $default;
    }

    /**
     * The proportions a new cover can be drawn in, width to height: an
     * ebook (5:8), a printed book (2:3, the usual one), an e-reader's
     * screen (3:4) and a square.
     */
    public const RATIOS = ['5:8' => [5, 8], '2:3' => [2, 3], '3:4' => [3, 4], '1:1' => [1, 1]];
    public const DEFAULT_RATIO = '2:3';
    /** The ones the image models before GPT Image 2 draw, in their fixed sizes (ImageSizes::FIXED). */
    public const FIXED_RATIOS = ['2:3', '1:1'];

    public static function ratio(mixed $value): string
    {
        return is_string($value) && isset(self::RATIOS[$value]) ? $value : self::DEFAULT_RATIO;
    }

    /** The proportions as a number, width over height. */
    public static function ratioValue(string $ratio): float
    {
        [$width, $height] = self::RATIOS[self::ratio($ratio)];
        return $width / $height;
    }

    /** The cover's proportions, as the image model reads them. */
    public static function ratioLine(string $ratio): string
    {
        return $ratio === '1:1' ? 'A square 1:1 format, the cover filling the whole image.'
            : 'A strict ' . $ratio . ' vertical ratio, the cover filling the whole image.';
    }

    /** The style tags the person can mix, as the image model reads them. */
    public const TAGS = [
        'classic' => 'classic, timeless literary design with refined serif typography',
        'editorial' => 'contemporary literary editorial design, daring modern typography, sharp conceptual framing and sophisticated bookstore polish',
        'clothbound' => 'clothbound edition, tactile woven linen or buckram bookcloth with crisp stamped foil patterns and timeless decorative ornament',
        'letterpress' => 'artisan letterpress print on heavy uncoated cotton paper with crisp impression, woodblock or metal display type and limited spot inks',
        'retro' => 'retro, mid-century print look with period typefaces and a few flat ink colours',
        'victorian' => 'Victorian, engraved ornament, decorative frames and period type',
        'baroque' => 'Baroque fine-art sensibility, dramatic chiaroscuro lighting, rich classical depth and theatrical shadow',
        'illuminated' => 'medieval illuminated manuscript craft with delicate gilded accents, jewel-toned pigments, intricate ornamental detail and aged parchment texture',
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
        'impressionist' => 'Impressionist fine-art painting, luminous broken brushwork, dappled natural light and atmospheric colour harmonies',
        'expressionist' => 'Expressionist art, raw emotional brushwork, bold angular forms, dramatic colour contrast and psychological intensity',
        'gouache' => 'velvety matte gouache painting with rich opaque brushwork, warm pigment layers and storybook tactile charm',
        'watercolour' => 'watercolour washes, soft edges and the texture of the paper',
        'charcoal' => 'expressive charcoal and graphite drawing on heavy textured paper with rich tonal smudges and intimate chiaroscuro',
        'lineart' => 'fine line art, ink drawing with few or no fills',
        'printmaking' => 'printmaking, woodcut, linocut or etching textures in limited colours',
        'screenprint' => 'silkscreen poster print, bold flat matte ink layers, subtle print grain and striking graphic silhouettes',
        'woodblock' => 'Japanese woodblock print, flat areas of colour and fine outlines',
        'risograph' => 'risograph print, grainy textures and overprinted spot colours',
        'folkart' => 'handcrafted folk art and woodcut storybook tradition with bold decorative motifs, naive charm and earthy pigments',
        'stainedglass' => 'luminous leaded stained-glass art with jewel-toned translucent facets and glowing backlit contrast',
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

    /** What the research on a book tells the designer who will draw its cover, spoiler-free. */
    public const BRIEF_POINTS = <<<'TEXT'
        - genre and subgenre, and the readership;
        - setting: place, period, world;
        - tone and mood;
        - the motifs, objects, symbols, places, landscapes and colours of the book's world that a cover could build on, spoiler-free: several clearly different ones from different parts of the book, never one favourite, so that each cover can take its own;
        - the main characters only by role, never by fate;
        - how covers of this book and its genre usually look, so the designer can avoid the commonplace;
        - a typographic direction that fits the book.
        Never mention the ending, twists, deaths, secret identities or late events. If the web has nothing on this book, work from its metadata and say less rather than invent.
        TEXT;

    /**
     * Instructions for the research that comes before the drawing: from
     * what the AI knows of a well-known book, which is quicker, and on the
     * web only for a book it is not sure of.
     */
    public const BRIEF_INSTRUCTIONS = "You write the research brief for the designer who will draw a book's cover.\n"
        . "First decide honestly whether you know this very book well from your own knowledge: its story, setting, period, tone and characters, with certainty and without mixing it up with another book of a similar title or by the same author. "
        . "Classics and widely read or much-discussed books usually are. When you do, write the brief from what you know and do NOT search the web: it only slows the cover down.\n"
        . "Search the web only when you are not sure: a book that may be newer than what you know, an obscure, little-known, small-press or self-published book, or one whose content you cannot recall with confidence. "
        . "Then search for this book (the publisher's and author's pages, reviews, library and bookseller records, interviews), and never fill the gaps with guesses.\n"
        . "Return only JSON matching the schema. brief is written in English, 6 to 10 short lines:\n" . self::BRIEF_POINTS . "\n"
        . 'summary is for the reader, in the language asked for: one or two short sentences on what kind of book it is and what its covers will build on, or avoid because it is commonplace. Plain words, spoiler-free.';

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
            $line = 'Style asked for, mixed into one coherent look: ' . implode('; ', $tags) . '.';
            if (count($tags) > 1) {
                $line .= ' Fuse ALL of these styles visibly and intentionally—give each style a clear role (for example typography and framing from one, brushwork or medium from another, colour and lighting from another) rather than dropping any tag or letting one cancel another out.';
            }
            array_push($lines, '', $line);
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
    public static function planReferences(array $references, string $cohesion = self::COHESION_UNIFORM, bool $volumeNumbers = true): string
    {
        $numbering = $volumeNumbers
            ? "Continue their numbering for the new books, in the same style, from each book's number in the series, and set the same kinds of words they show (the series' name, for example) and no others. "
            : "Do NOT number the new covers (set volumeMark to \"none\" and volumeText to \"\" for every cover), and set only the title, subtitle if needed, and author's name (plus series name only if they show it). ";
        if ($cohesion === self::COHESION_COLLECTION) {
            return "The attached images are " . self::referencesWhat($references) . ", chosen as the editorial voice every new cover must belong to, in this order:\n"
                . self::referenceList($references)
                . "Read them closely to capture the collection's shared typographic family, artistic medium, visual finish, margin discipline and level of restraint—write those into concept, typography, layout, technique, recurringElement and volumeMark. "
                . $numbering
                . "Do NOT lock the new covers into copying the attached covers' exact composition, framing or background colour: give each new book its own distinct palette (harmonious with the attached covers' finish and saturation), fresh composition and story-specific motif.\n";
        }
        return "The attached images are " . self::referencesWhat($references) . ", chosen as the look every new cover must keep, in this order:\n"
            . self::referenceList($references)
            . "Base the plan on them instead of inventing a system. Read them closely and write in concept, typography, layout, palette, technique, recurringElement and volumeMark exactly what they show: "
            . "the typefaces, weights, case, sizes, colours and places of the title, the author's name, the series' name and the volume mark; the grid and margins; the colours; the image-making technique and its finish; the element they repeat; and how each volume is numbered or marked. "
            . $numbering
            . "The direction, the style asked for and the notes only shape each new cover's motif, within that system.\n";
    }

    /**
     * What the image model makes of the covers the reader chose from the
     * library, attached to the request in this order.
     *
     * @param list<array{title: string, seriesIndex: ?float}> $references
     */
    public static function drawReferences(array $references, int $pasted = 0, string $cohesion = self::COHESION_UNIFORM, bool $volumeNumbers = true): string
    {
        $which = $pasted === 0 ? 'The attached images are' : 'The first ' . count($references) . ' attached images are';
        $numbering = $volumeNumbers
            ? "mark the volume as they do, continuing their numbering with this book's own number, and show the same kinds of words they show and no others. "
            : 'do NOT add any volume number or numeral to the cover, and show only this book\'s own words. ';
        if ($cohesion === self::COHESION_COLLECTION) {
            return "\n" . $which . ' ' . self::referencesWhat($references, 'collection') . ", chosen as the editorial voice this cover belongs to:\n"
                . self::referenceList($references)
                . "Draw this book's cover as a distinct companion from the same publishing collection: keep the attached covers' typographic family, editorial craft, artistic medium and visual finish; "
                . $numbering
                . "Do NOT clone their layout, framing, silhouette or background colour: give this cover its own planned palette, fresh composition and story-specific motif. Do not copy any attached cover's title or image.\n";
        }
        return "\n" . $which . ' ' . self::referencesWhat($references) . ", chosen as the look this cover must keep:\n"
            . self::referenceList($references)
            . "Draw this book's cover as one more volume of that series: set its words in exactly the same typefaces, weights, sizes, case, letter-spacing, colours and places as the attached covers' words; "
            . 'keep the same layout grid, palette, illustration technique, recurring graphic element, framing and level of detail; '
            . $numbering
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

    /**
     * What the covers the reader chose from the library are: of the series'
     * other books, or also of other books by the same author.
     *
     * @param list<array{sameSeries?: bool}> $references
     */
    private static function referencesWhat(array $references, string $group = 'series'): string
    {
        foreach ($references as $reference) {
            if (($reference['sameSeries'] ?? true) === false) {
                return 'covers the reader chose from the library, of other books of this ' . $group . ' or by the same author';
            }
        }
        return 'covers the reader already has for other books of this ' . $group;
    }

    /** @param list<array{title: string, seriesIndex: ?float}> $references */
    private static function referenceList(array $references): string
    {
        $lines = '';
        foreach (array_values($references) as $index => $reference) {
            // A book of another series keeps its number to itself.
            $number = ($reference['sameSeries'] ?? true) ? ($reference['seriesIndex'] ?? null) : null;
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
        You are the art director of these book covers, aiming for museum- and bookstore-worthy design craft. Before any cover is drawn, choose the themes of the covers the app is about to draw at the same time: one theme per cover for a single book; for a set of books, one theme per set, defining the shared conceptual lens and visual voice across all the books in the set.
        A theme is an unexpected, sharp graphic idea rooted in the book(s) themselves: their world, tension, symbols, period, atmosphere and voice. Build each one from the research and the books' details, never from a formula, and reject every cliché: no generic genre tropes unless radically reinvented, no lazy "one centred icon over a plain background", and no spoilers.
        The themes must be clearly different from each other and from the themes already drawn, if any are listed: a genuinely different conceptual angle and visual voice, not the same idea in other colours. Give each theme its own central subject, taken from a different part of the book's world (another object, place, symbol, character role, moment of atmosphere or abstract idea), its own kind of composition and, when the reader chose no style, its own medium and colour world. Never build two themes on the same central motif, and never return to the central motif of a theme already drawn, even under another name, from another angle or in another style: the reader asking for more versions wants to see other ideas. Do not let one motif of the research dominate: it lists several so that each theme can take a different one. Some kinds of idea, only as examples and never as a menu: an everyday object from the book cropped dramatically or turned surreal; expressive display lettering woven into the book's world; an architectural or atmospheric vista from an unexpected scale or vantage point; a striking graphic pattern made from the book's motifs; two motifs fused into a witty visual metaphor; a quiet, haunting close-up with generous negative space. Find the ones these books truly ask for, which may be none of these.
        When choosing themes for a set of books:
        - In collection mode, each theme defines a shared editorial voice, artistic medium and conceptual thread so the books clearly belong to the same publishing house while each volume gets its own distinct composition, colour story and visual metaphor.
        - In uniform mode, each theme defines one memorable graphic architecture shared across every volume, with intentional per-volume colour shifts and story-specific imagery.
        The reader's notes come first; then the images they attached, the style tags they chose and the covers they chose from the library. When they chose style tags, attached images or chose covers, the aesthetic and technique come from those (fusing every chosen style tag together intentionally): the themes are then only about the idea and the image, and say nothing of technique or palette. Otherwise, give each theme the image-making technique, surface finish and colour sensibility that genuinely fit the book's world and tone, clearly distinct from the other themes'.
        Return only JSON matching the schema, with exactly the number of themes asked for:
        - name: two to five words naming the theme, in the reader's language, shown to the reader under the covers.
        - idea: in English, for the designer and the image model, two or three crisp sentences: the central subject first, then the conceptual angle, visual voice and compositional attitude; and, only when no style, image or cover was chosen, the artistic medium, finish and palette direction.
        TEXT;
    public const MAX_THEME_NAME = 80;
    public const MAX_THEME_IDEA = 1200;
    /** The names of the themes drawn before, which new ones must not repeat, the newest this many. */
    public const MAX_THEMES_DRAWN = 24;
    /** What a cover drawn from a theme makes of the research: the theme's subject, not the research's best-known motif. */
    public const THEME_LEADS = 'This theme decides the central image and composition of this version: build it on the theme\'s own subject, and take from the research brief only what serves that subject, not its other motifs.';
    /** How much of each theme drawn before the new ones read, enough for its central subject. */
    public const MAX_DRAWN_IDEA = 280;

    /**
     * The themes drawn before as a request sends them: a name, or a name and
     * its idea, cut to size; the newest MAX_THEMES_DRAWN, each once.
     *
     * @return list<array{name: string, idea: string}>
     */
    public static function drawnThemes(mixed $drawn): array
    {
        $themes = [];
        foreach (is_array($drawn) ? array_slice(array_values($drawn), -self::MAX_THEMES_DRAWN) : [] as $theme) {
            $name = is_string($theme) ? $theme : (is_array($theme) && is_string($theme['name'] ?? null) ? $theme['name'] : '');
            $idea = is_array($theme) && is_string($theme['idea'] ?? null) ? $theme['idea'] : '';
            $name = trim(mb_substr($name, 0, self::MAX_THEME_NAME));
            if ($name === '' || isset($themes[mb_strtolower($name)])) {
                continue;
            }
            $idea = trim((string) preg_replace('/\s+/u', ' ', $idea));
            if (mb_strlen($idea) > self::MAX_DRAWN_IDEA) {
                $idea = rtrim(mb_substr($idea, 0, self::MAX_DRAWN_IDEA - 1)) . '…';
            }
            $themes[mb_strtolower($name)] = ['name' => $name, 'idea' => $idea];
        }
        return array_values($themes);
    }

    /**
     * What the themes read of the themes drawn before, which new ones must
     * not repeat.
     *
     * @param list<array{name: string, idea: string}> $drawn
     * @return list<string>
     */
    public static function drawnLines(array $drawn): array
    {
        if ($drawn === []) {
            return [];
        }
        $lines = ['', 'Themes already drawn, not to repeat: each new theme takes a central subject, composition and treatment unlike all of these:'];
        foreach ($drawn as $theme) {
            $lines[] = '- ' . $theme['name'] . ($theme['idea'] === '' ? '' : ': ' . $theme['idea']);
        }
        return $lines;
    }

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

    /** Instructions for planning a curated collection: shared editorial voice, distinct covers. */
    public const PLAN_COLLECTION_INSTRUCTIONS = <<<'TEXT'
        You are an acclaimed literary art director planning a curated collection of book covers as a whole, before any cover is drawn. Think of how the finest publishing imprints design a collection: side by side on a shelf, the books unmistakably belong to the same editorial house through their typographic voice, artistic medium, visual finish and craft—yet each cover is a striking, individual piece of graphic design with its own composition, its own colour story and its own visual idea.
        Plan the entire set together first, thinking about shelf choreography, contrast and rhythm across all the books. Never design a rubber-stamp template where only one central object swaps out on the same backdrop. Follow the direction, the style tags asked for and the reader's notes, and build deeply on the research about each book. When multiple style tags are combined, weave EVERY chosen tag unmistakably into the plan—giving each style a clear role across typography, composition, technique and palette so contrasting styles fuse into an unexpected, cohesive hybrid rather than cancelling each other out. Let the chosen styles, notes and book research completely dictate the aesthetic, medium and surface finish without imposing any unrequested default look.
        Return only JSON matching the schema. Write in English, except the words set on the covers:
        - concept: the collection's shared visual voice and thematic thread.
        - shelfArc: how the covers converse side by side on a shelf—the colour contrast or progression across the books, shifts between dark/light or intimate/expansive moods, and how their compositions vary (scale, cropping, vantage point, negative space) so no two covers repeat the same silhouette or framing.
        - typography: the shared typographic family and craft across every cover: the exact typeface(s) (name real typefaces or describe them precisely), weights, case, letter-spacing and styling for title, subtitle, author (and volume mark only if volume numbering is requested), and how titles with a colon or two parts are broken. Keep the typographic voice unmistakable across the collection while letting placement and scale adapt naturally to each cover's composition with a disciplined eye.
        - layout: the shared compositional principles—margin discipline, visual balance and text-image interplay—while explicitly encouraging distinct compositions across the books rather than one locked slot.
        - palette: the collection's shared colour philosophy—saturation level, lighting/tonal mood and how each book's own dominant palette harmonises on a shelf without repeating the same colours.
        - technique: the shared image-making medium and surface finish that realise the chosen styles and suit the books.
        - recurringElement: a subtle unifying graphic signature if fitting (a thin rule, small mark or margin rhythm), or "none" when typography and medium alone carry the unity best.
        - volumeMark: follow the volume numbering instruction below; set to "none" unless volume numbering is requested.
        - covers: one entry per book, in the order given, with its bookId; the exact words set on it (titleText, subtitleText, authorText, volumeText; an empty string where there are none, and always "" for volumeText when volume numbering is off), keeping each book's spelling; palette (this book's own 2 to 4 colours with hex codes and roles, clearly distinct from the other books' dominant colours yet harmonious in the collection); composition (this cover's own framing, scale, cropping, breathing room and where title and author sit relative to the image—deliberately distinct from its neighbours); and motif (this book's own sharp, spoiler-free visual metaphor from its story).
        TEXT;

    /** Instructions for planning a uniform series: one locked visual architecture, distinct per-volume accents and imagery. */
    public const PLAN_INSTRUCTIONS = <<<'TEXT'
        You are the art director of a book series' covers. Before any cover is drawn, plan one unified visual system for this set, and each cover's words, colour accent, internal framing and motif, so that every cover is unmistakably part of the same matching set on a shelf. Follow the direction, the style tags asked for and the reader's notes, and build deeply on the research about each book. When multiple style tags are combined, weave EVERY chosen tag unmistakably into the plan—giving each style a clear role across typography, composition, technique and palette so contrasting styles fuse into an unexpected, cohesive hybrid rather than cancelling each other out. Let the chosen styles, notes and book research completely dictate the aesthetic, medium and surface finish without imposing any unrequested default look.
        Unified does not mean monotonous or lazy: keep the architecture locked (typography, text placement, grid, medium and recurring element), while giving the set real shelf life through intentional per-volume colour shifts and genuinely inventive, story-specific imagery that plays smartly with the layout—never merely pasting different small icons into the exact same blank centre.
        Return only JSON matching the schema. Write in English, except the words set on the covers:
        - concept: the set's shared visual idea and graphic architecture.
        - shelfArc: how the series evolves visually from volume to volume on a shelf—how the volume-specific colour shifts, visual motifs and tonal mood progress across the books so the set feels curated rather than repetitive.
        - typography: the exact treatment of every text element, identical on every cover: for the title, the subtitle line, the author's name (and the volume mark only if volume numbering is requested), the typeface (name a real typeface or describe it precisely), weight, case, letter-spacing, size relative to the cover, colour logic and exact position; and how a title with a number, a colon or two parts is split into lines. Describe it so precisely that two illustrators would set identical lettering.
        - layout: the locked grid: where the type sits, where the image sits, the margins and the framing.
        - palette: the shared palette architecture with hex codes—which anchor colours stay constant (such as background and text tones) and which dominant or accent colour shifts intentionally from volume to volume.
        - technique: the image-making medium and surface finish that realise the chosen styles and suit the books.
        - recurringElement: the graphic element every cover repeats.
        - volumeMark: follow the volume numbering instruction below; set to "none" unless volume numbering is requested.
        - covers: one entry per book, in the order given, with its bookId; the exact words set on it (titleText, subtitleText, authorText, volumeText; an empty string where there are none, and always "" for volumeText when volume numbering is off), keeping each book's spelling and splitting every title the same way; palette (this volume's exact colours with hex codes, applying the set's shared anchor colours plus this volume's distinct dominant/accent colour); composition (how this volume's illustration inhabits and plays with the locked grid—scale, vantage point, cropping and depth); and motif (its own evocative, spoiler-free visual metaphor from its story).
        Only the words, the motif, the volume's colour shift, the internal framing of the illustration and (when requested) the volume mark change from cover to cover; the type treatment, its sizes and places, the grid, the technique and the recurring element stay locked.
        TEXT;
    public const MAX_PLAN_FIELD = 1500;

    /**
     * A plan as the page sends it back with each cover, with only the
     * fields it may have and each text cut to size; null when it is not one.
     *
     * @return array{concept: string, shelfArc: string, typography: string, layout: string, palette: string, technique: string, recurringElement: string, volumeMark: string,
     *     covers: list<array{bookId: string, titleText: string, subtitleText: string, authorText: string, volumeText: string, palette: string, composition: string, motif: string}>}|null
     */
    public static function plan(mixed $plan): ?array
    {
        if (!is_array($plan) || !is_array($plan['covers'] ?? null)) {
            return null;
        }
        $text = static fn (mixed $value): string => is_string($value) ? trim(mb_substr($value, 0, self::MAX_PLAN_FIELD)) : '';
        $clean = [];
        foreach (['concept', 'shelfArc', 'typography', 'layout', 'palette', 'technique', 'recurringElement', 'volumeMark'] as $field) {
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
            foreach (['titleText', 'subtitleText', 'authorText', 'volumeText', 'palette', 'composition', 'motif'] as $field) {
                $entry[$field] = $text($cover[$field] ?? null);
            }
            $clean['covers'][] = $entry;
        }
        return $clean;
    }

    /** Whether a plan carries any volume numbering on its covers. */
    public static function planHasVolumeNumbers(array $plan): bool
    {
        foreach ($plan['covers'] ?? [] as $cover) {
            if (is_array($cover) && trim((string) ($cover['volumeText'] ?? '')) !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * What the image prompt says of the set's plan, and of this book's cover
     * in it.
     *
     * @param array<string, mixed> $plan as plan() gives it
     * @return list<string>
     */
    public static function planLines(array $plan, string $bookId, string $cohesion = self::COHESION_UNIFORM, bool $volumeNumbers = true): array
    {
        return [...self::planSetLines($plan, $cohesion, $volumeNumbers), ...self::planCoverLines($plan, $bookId, $volumeNumbers)];
    }

    /**
     * The plan's part every cover of the set shares.
     *
     * @param array<string, mixed> $plan as plan() gives it
     * @return list<string>
     */
    public static function planSetLines(array $plan, string $cohesion = self::COHESION_UNIFORM, bool $volumeNumbers = true): array
    {
        $collection = $cohesion === self::COHESION_COLLECTION;
        $lines = ['', $collection
            ? 'The editorial plan for this collection\'s covers, made before any of them was drawn; every cover shares the collection\'s typographic voice, medium and finish while keeping its own planned palette, composition and motif:'
            : 'The plan of this set\'s covers, made before any of them was drawn; every cover follows it exactly:',
            'Concept: ' . $plan['concept'],
        ];
        if (($plan['shelfArc'] ?? '') !== '') {
            $lines[] = ($collection ? 'Shelf rhythm across the collection: ' : 'Shelf progression across the set: ') . $plan['shelfArc'];
        }
        array_push($lines,
            ($collection ? 'Typography, same family and editorial craft on every cover: ' : 'Typography, identical on every cover: ') . $plan['typography'],
            ($collection ? 'Editorial layout principles: ' : 'Layout: ') . $plan['layout'],
            ($collection ? 'Collection colour philosophy: ' : 'Palette: ') . $plan['palette'],
            'Technique: ' . $plan['technique'],
            'Recurring element: ' . $plan['recurringElement'],
            'Volume mark: ' . ($volumeNumbers ? $plan['volumeMark'] : 'none — do not add any volume number or numeral to the cover'),
        );
        return $lines;
    }

    /**
     * The plan's part for this book's cover.
     *
     * @param array<string, mixed> $plan as plan() gives it
     * @return list<string>
     */
    public static function planCoverLines(array $plan, string $bookId, bool $volumeNumbers = true): array
    {
        $lines = [];
        foreach ($plan['covers'] as $cover) {
            if ($cover['bookId'] === $bookId) {
                $volumeText = $volumeNumbers ? $cover['volumeText'] : '';
                array_push($lines, '', 'This cover, exactly as planned:',
                    'Title as set: ' . $cover['titleText'],
                    'Subtitle line: ' . ($cover['subtitleText'] !== '' ? $cover['subtitleText'] : '(none)'),
                    'Author line: ' . $cover['authorText'],
                    'Volume mark: ' . ($volumeText !== '' ? $volumeText : '(none)'));
                if (($cover['palette'] ?? '') !== '') {
                    $lines[] = 'Palette for this cover: ' . $cover['palette'];
                }
                if (($cover['composition'] ?? '') !== '') {
                    $lines[] = 'Composition for this cover: ' . $cover['composition'];
                }
                $lines[] = 'Motif: ' . $cover['motif'];
            }
        }
        return $lines;
    }

    public static function planSchema(): array
    {
        $strings = static fn (array $names): array => array_fill_keys($names, ['type' => 'string']);
        $cover = ['bookId', 'titleText', 'subtitleText', 'authorText', 'volumeText', 'palette', 'composition', 'motif'];
        $fields = ['concept', 'shelfArc', 'typography', 'layout', 'palette', 'technique', 'recurringElement', 'volumeMark'];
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
        - Words: every word on the cover against the words it must carry, letter by letter. The title, subtitle, author's name and (only when specified) volume mark read exactly as given and are correctly spelled, with no missing, doubled, swapped, garbled or invented letters or accents, and there is no other text: no stray letters, unrequested volume numbers or numerals, captions, taglines, publisher names, barcodes or prices.
        - Typography: text cut off by the edges, unreadable, or lost in the image.
        - Gross defects: obvious artifacts, malformed hands, faces or bodies, melted or broken shapes, smudges, seams, an unintended border or frame, a mock-up or 3D book instead of a flat cover, or an image that does not fill the frame.
        - The series or collection: when a plan is given or other covers of the set are attached, follow the set's cohesion mode. In uniform mode, flag a cover that plainly breaks their locked system: another typeface or type style, the title, author or volume mark in another place, a missing or wrong volume mark (when volume numbering is enabled), or a clearly different technique (planned per-volume colour shifts and varied internal framing are intentional and never a problem). In collection mode, flag only a cover that plainly breaks the collection's shared editorial voice (an unrelated typeface family or a clashing artistic medium/finish) or lazily copies the attached cover's composition or imagery instead of its own planned motif—different palettes, compositions and text placements from the attached cover are intentional and never a problem.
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
    public static function reviewShared(array $planSet, array $compare, string $noteLanguage, string $cohesion = self::COHESION_UNIFORM): string
    {
        $lines = ['Write the note in this language: ' . $noteLanguage . '.'];
        if ($planSet !== [] || $compare !== []) {
            $lines[] = $cohesion === self::COHESION_COLLECTION
                ? 'Cohesion mode: collection (shared typographic family, artistic medium and finish; different palettes, compositions and text placements are intentional).'
                : 'Cohesion mode: uniform series (locked visual system, grid and typography placement; planned per-volume colour shifts are intentional).';
        }
        if ($compare !== []) {
            array_push($lines, '', $cohesion === self::COHESION_COLLECTION
                ? 'The ' . (count($compare) === 1 ? 'next attached image is another cover' : count($compare) . ' next attached images are other covers')
                    . ' of the same collection, for typographic voice, medium and finish only (do not expect the same layout, composition, colours, words or motifs):'
                : 'The ' . (count($compare) === 1 ? 'next attached image is a cover' : count($compare) . ' next attached images are covers')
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
    public static function reviewText(array $book, bool $series, array $planCover, ?string $asked = null, bool $volumeNumbers = true): string
    {
        $lines = ['Check the last attached image, the new cover of:', ...$book];
        if ($planCover === []) {
            array_push($lines, '', 'The words it must carry: the title and the author\'s name exactly as given above'
                . ($series && $volumeNumbers ? ', and optionally the volume\'s number or mark' : '') . '; nothing else. A subtitle may be left out.');
        } else {
            array_push($lines, ...$planCover);
        }
        if (($series || $planCover !== []) && !$volumeNumbers) {
            $lines[] = 'No volume numbers, Roman numerals or "Book/Vol." labels should appear on the cover unless part of the title.';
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
    /** What the conversation knows when the first covers were redrawn from the ones the books already have. */
    public const FROM_CURRENT = 'The first covers were redrawn from the covers the books already have in the library (current: true), keeping their composition and imagery and changing what the reader asked; nothing was researched.';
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
        - When the reader asks for new or more versions without saying what they should be, give each one a genuinely new idea: a central subject, composition and treatment unlike every version drawn so far and unlike each other, never the same motif again in another colour or framing.
        - When a request is ambiguous (which version, or what exactly to change), ask one short question in reply and draw nothing.
        - When the reader only asks something, answer it and draw nothing.
        Each entry of redraw:
        - from: the number of the version it changes, or 0 for a new cover based on no version.
        - keep: in English, for the image model, a precise description of that version as you see it, of everything the reader did not ask to change: the concept and motif, the composition, the palette with its colours, the typefaces, their case and where each line of words sits, the technique. An empty string for a new cover.
        - change: in English, for the image model, exactly what to do differently, with any words to set spelled letter by letter.
        - label: two to five words in the reader's language naming the change, shown under the new cover.
        - current: true when the cover is redrawn from the cover the book already has in the library, false otherwise.
        When the reader asks to rework the cover the book already has rather than a new design (keep it and change its style, clean it up, take words off it), draw it from that cover: current true, from 0, keep empty, and change saying what to change; its composition and imagery stay. A version drawn again from one that came from the current cover is drawn from it too: current true.
        The reader may attach images to the request or to a message as references. When a change uses one, write in change, in words, exactly what to take from it (the palette with its colours, the kind of lettering, the technique, the composition, an element): the image model gets the images too, but follows your words first. Never take an image's words, logos or signatures.
        Never add words to a cover other than the title, the subtitle and the author's name, unless the reader asks for them. No volume number or series number either, unless the reader asks for one or the covers of the series the reader chose from the library show one.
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
    public static function chatContext(array $book, ?string $brief, array $tags, ?string $notes, array $planLines, array $references, string $language,
        bool $current = false): string
    {
        $lines = ['The reader\'s language: ' . $language . '.', '', 'Book:', ...$book];
        array_push($lines, ...self::direction($brief, $tags, $notes));
        if ($current) {
            array_push($lines, '', self::FROM_CURRENT);
        }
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
     * @return array{reply: string, redraw: list<array{from: int, keep: string, change: string, label: string, current: bool}>}|null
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
                'label' => $text($entry['label'] ?? null, 80), 'current' => ($entry['current'] ?? false) === true];
        }
        $reply = $text($answer['reply'], self::MAX_CHAT_TEXT);
        return $reply === '' && $redraw === [] ? null : ['reply' => $reply, 'redraw' => $redraw];
    }

    public static function chatSchema(): array
    {
        $fields = ['from', 'keep', 'change', 'label', 'current'];
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'reply' => ['type' => 'string'],
                'redraw' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => ['from' => ['type' => 'integer'], 'keep' => ['type' => 'string'], 'change' => ['type' => 'string'], 'label' => ['type' => 'string'],
                        'current' => ['type' => 'boolean']],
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
        You are the designer of this series' covers, talking with the reader in a conversation beside the covers. The app drew sets of covers with an image model from your plan and the reader's choices: each set gives every book of the set one cohesive voice (either a curated publishing collection with distinct palettes and compositions per book, or a unified matching layout), its first cover drawn first and the others as its companions. Every cover was checked before the reader saw it. They are attached as small previews; the sets are numbered, and inside a set the books are numbered in reading order as listed below.
        The reader asks for changes or asks questions. Answer in the reader's language, given below, briefly and plainly, as a designer talks to a client: one to three short sentences, no jargon, no lists unless asked.
        A cover is never edited: a change is a new drawing from the start, which costs as much as a new cover. So:
        - When the reader asks for a change to a set's look (its palette, type, layout, motif, volume marks), or for a new set, draw a new set: one entry with an empty books list. It draws every book again, as a new set beside the others.
        - When the change is to some covers of a set only (one book's title, its volume mark, a detail of one cover), draw only those: one entry with the set and the numbers of those books, drawn again in their set.
        - When a request is ambiguous (which set, which books, or what exactly to change), ask one short question in reply and draw nothing.
        - When the reader only asks something, answer it and draw nothing.
        - When the reader asks for new or more sets without saying what they should be, give each one a genuinely new idea: a concept, motifs and treatment unlike every set drawn so far and unlike each other.
        Draw only what the reader asked for: at most 2 new sets in one answer.
        Each entry of redraw:
        - set: the number of the set it changes, or 0 for a new set based on none.
        - books: the numbers of the books to draw again in that set, or an empty list for a whole new set.
        - keep: in English, for the image model, a precise description of everything the reader did not ask to change, as you see it: for a whole set, the set's look (the concept and motif, the composition, the palette with its colours, the typefaces, their case and where each line of words sits, the volume marks, the technique); for some covers, those covers. An empty string for a new set based on none.
        - change: in English, for the image model, exactly what to do differently, with any words to set spelled letter by letter.
        - label: two to five words in the reader's language naming the change, shown with the new covers.
        - current: true when the covers are redrawn from the covers the books already have in the library, false otherwise.
        When the reader asks to rework the covers the books already have rather than a new design (keep them and change their style, clean them up, take words off them), draw a new set from those covers: current true, set 0, an empty books list, keep empty, and change saying what to change; each cover keeps its own composition and imagery. Covers drawn again in a set that came from the current covers are drawn from them too: current true.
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
    public static function seriesChatContext(array $books, array $tags, ?string $notes, array $references, string $language, ?string $cohesion = null, ?bool $volumeNumbers = null,
        bool $current = false): string
    {
        $lines = ['The reader\'s language: ' . $language . '.', '', 'The books of the series, in reading order:', ...$books];
        array_push($lines, ...self::direction(null, $tags, $notes));
        if ($current) {
            array_push($lines, '', self::FROM_CURRENT);
        }
        if ($cohesion !== null) {
            array_push($lines, '', $cohesion === self::COHESION_COLLECTION
                ? 'Visual unity: same collection (shared typographic family, medium and visual finish, with distinct palettes, compositions and motifs per book).'
                : 'Visual unity: uniform series (matching layout grid, typography placement, technique and recurring element across volumes).');
        }
        if ($volumeNumbers !== null) {
            array_push($lines, '', $volumeNumbers
                ? 'Volume numbers: on (each cover carries a consistent volume number or mark).'
                : 'Volume numbers: off (do not put volume numbers or numerals on the covers unless the reader asks).');
        }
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
     * @return array{reply: string, redraw: list<array{set: int, books: list<int>, keep: string, change: string, label: string, current: bool}>}|null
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
                'change' => $change, 'label' => $text($entry['label'] ?? null, 80), 'current' => ($entry['current'] ?? false) === true];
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
                        'keep' => ['type' => 'string'], 'change' => ['type' => 'string'], 'label' => ['type' => 'string'], 'current' => ['type' => 'boolean']],
                    'required' => ['set', 'books', 'keep', 'change', 'label', 'current'],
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

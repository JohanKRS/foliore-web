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
    /** Each cover of the set its own design, sharing nothing: drawn without the set's first cover beside it. */
    public const COHESION_FREE = 'free';
    public const COHESIONS = [self::COHESION_COLLECTION, self::COHESION_UNIFORM, 'lettering', 'title', 'author', 'technique', 'palette', 'frame', self::COHESION_FREE];

    /**
     * The visual unities that keep one thing identical on every cover of a
     * set and leave the rest of each cover free: what the covers share, and
     * what changes from one to the next.
     */
    private const SHARED = [
        'lettering' => [
            'shares' => "the lettering: the title and the author's name set in the same typefaces, weights, case, letter-spacing, size relative to the cover, colour logic and exact places on every cover",
            'free' => 'each cover has its own composition, imagery, palette and artistic medium',
        ],
        'title' => [
            'shares' => "only the title's lettering: the same typeface, weight, case, letter-spacing, size relative to the cover, colour logic and exact place on every cover",
            'free' => "the author's name is placed and styled as each design needs, and each cover has its own composition, imagery, palette and artistic medium",
        ],
        'author' => [
            'shares' => "only the author's name: the same typeface, weight, case, letter-spacing, size relative to the cover, colour logic and exact place on every cover, like a publisher's signature",
            'free' => "the title's lettering and its place, the composition, the imagery, the palette and the artistic medium change from cover to cover",
        ],
        'technique' => [
            'shares' => 'only the artistic medium: the same image-making technique, brushwork or print process and surface finish on every cover',
            'free' => 'the typography, the place of the words, the layout and the palette change from cover to cover',
        ],
        'palette' => [
            'shares' => 'only the palette: the same few colours, with hex codes, in the same roles (ground, image and lettering) on every cover',
            'free' => 'the typography, the place of the words, the layout, the imagery and the artistic medium change from cover to cover',
        ],
        'frame' => [
            'shares' => 'only the frame: the same border, band or panel device, in the same proportions and place on every cover, with the words in the same zone of it',
            'free' => 'the artwork inside the frame has its own composition, imagery and colour accents on each cover',
        ],
    ];

    /**
     * Positive execution instructions read by the image model: flat print-ready
     * craft, architectural typography, exact lettering and faithful execution of
     * the art brief below—kept free of negative cliché lists that pull image
     * generators toward the very tropes they name.
     */
    public const INSTRUCTIONS = <<<'TEXT'
        You are an award-winning literary book-cover art director. Render one finished front cover for this book: a flat, print-ready cover filling the entire canvas edge to edge, with no 3D book, no mockup, no spine, and no outer borders or margins.
        Compose the title silhouette and picture together, with a visual hierarchy suited to this book. Give the actual letters a distinctive construction borrowed from this image's contours, tools or materials. Carry one such feature through the alphabet. Make one precise connection between a specific stroke or gap and a feature of the image. In a quiet design this can be a shared curve or a carefully shaped interval of empty space.
        Fit words by hand for the given canvas. Use optical spacing and deliberate line breaks at natural reading boundaries. Give the author's name its own intentional rhythm and alignment within the design. Keep the title and author clear at thumbnail size. Preserve essential strokes, open counters, accents and punctuation even when planes overlap.
        Render each requested line once in its original language and script. Use the planned text lines when provided, otherwise the book's title, author and any supplied subtitle. Quotation marks delimiting fields, labels, series metadata and design descriptions are instructions only. No extra words, blurbs, logos or barcodes. Follow explicit reader changes, reference constraints and shared series lettering before inventing new forms.
        Render the planned scene, lighting, palette and medium edge to edge with the surface finish of that medium.
        Keep the imagery spoiler-free.
        TEXT;

    /**
     * Creative-direction craft read ONLY by the text/reasoning art director
     * (never sent to the image model): bans lazy templates and genre clichés,
     * pushes genuinely distinct compositional archetypes, enforces multi-tag
     * fusion and demands concrete, drawable visual briefs.
     */
    public const ART_DIRECTION = <<<'TEXT'
        Art-direction discipline (for your design thinking—never repeat negative cliché lists verbatim in image briefs):
        - Reject every lazy template and genre cliché: never default to stock-photo staging, glossy generic AI sheen, literal plot-scene illustrations, or tired tropes (a lone figure seen from behind, a glowing weapon, a castle in clouds, a generic sunset, a silhouette couple). Actively break the stale default of "title centred at top, one isolated icon floating in the middle, author centred at bottom".
        - Start with the actual words. Sketch the silhouette of the title and the dominant shape of the picture as a pair. If another title could be dropped in unchanged, redesign their relationship. A restrained cover can achieve this through alignment, countershape or spacing alone.
        - Specify a drawable alphabet. Derive at least two repeatable features from the medium or motif: stroke contrast, terminal angle, curve tension, counter shape, joins or rhythm. Show how they affect a letter or character that actually occurs. A font name or a texture applied over ordinary type is insufficient. Respect the script, reading order and all accents. Let an explicit request for plain type or a particular face stand.
        - Give the author a designed signature with a precise anchor, scale and a visible relationship to the title. Decide which words lead at thumbnail size. Fit a short title by its silhouette. For long titles group phrases by meaning, vary widths or line lengths before reducing the whole name, and keep every word readable. Protect the identifying strokes at any overlap.
        - In each interaction field, write ONE short executable sentence naming a specific character, word or gap in this title, the exact edge or form it meets in the picture, and which part stays visible. For a purely typographic cover use the space or rhythm between letters as the picture. Never add illustrative props just to connect them. Where the series fixes the lettering, make the image meet the fixed type.
        - Compare the proposed silhouettes, letter construction and reading paths at thumbnail size. Revise near-duplicates before returning the requested versions. Honour fixed elements and the reader's choices throughout.
        - Vary compositional archetypes radically across versions and across books in a collection (inspiration only, never a rigid menu):
          1. Typographic architecture—expressive display lettering is the dominant visual structure, cropped, stacked, diagonal, or physically woven behind/through a single sharp motif;
          2. Extreme macro / tactile crop—one unexpected, story-specific object, material or human gesture magnified and cropped boldly off the canvas edges;
          3. Conceptual fusion / visual pun—two contrasting elements from the book's central paradox merged into one sharp graphic silhouette, double-meaning or surreal optical juxtaposition;
          4. Unexpected vantage & scale—steep bird's-eye geometry, dramatic low-angle perspective, architectural threshold/window, or vast atmospheric negative space;
          5. Asymmetric graphic division—bold off-centre focal block, split-frame/diptych, daring colour-field or disciplined geometric tension;
          6. Atmospheric light & shadow—dramatic shadow-play, reflection, raking light beam, weather or haunting still-life depth.
        - Style neutrality & tag fusion: let the book's world, reader's notes and chosen style tags completely dictate the aesthetic, medium and surface finish—never impose an unrequested default look (such as artificial paper grain, vintage ageing or timid beige minimalism). When multiple style tags are chosen, fuse EVERY tag concretely by assigning each a visible role across typography, composition, medium/brushwork and colour/lighting so contrasting styles create a bold, cohesive hybrid rather than cancelling each other out.
        - Write only visible decisions in the brief. Describe focal scale, shape, placement and contrast. Include light and depth when the medium calls for them. Flat graphic or type-only designs can describe planes, cuts and intervals alone.
        TEXT;

    public const COLLECTION = <<<'TEXT'
        This cover belongs to a curated publishing collection. Preserve the family's distinctive stroke shapes, recurring letter details, author treatment, artistic medium and finish. Recompose the words around this book's own motif, creating its own silhouette and colour emphasis. The shared lettering should be recognisable with the pictures hidden.
        TEXT;

    public const SERIES = <<<'TEXT'
        This cover is one volume of a series with a unified visual system. Preserve the exact letter construction, author signature, title zone, grid, technique and recurring element. Fit this title to the same anchors, reflowing the words within the zone as length requires. Vary the scene, internal scale, interaction with the letters and colour accent according to this volume's story and plan.
        TEXT;

    public const VOLUME_NUMBERS_ON = 'Show the volume number or volume mark tastefully and consistently across the series (for example a numeral, Roman numeral or small badge matching the series).';
    public const VOLUME_NUMBERS_OFF = 'Do NOT print any volume number, series number, Roman numeral, "Book 1" or "Vol. 1" label or numbering mark anywhere on the cover (keep a number only if it is literally part of the book\'s title).';
    /**
     * A cover of one book drawn beside covers of its series the reader chose
     * from the library: numbered only when they are.
     */
    public const VOLUME_NUMBERS_AS_REFERENCES = 'Number this cover only as the covers of its series the reader chose from the library are numbered: if they show a volume number or mark, show this book\'s number the same way, in the same style and place; if they show none, do NOT print any volume number, Roman numeral, "Book 1" or "Vol. 1" label or numbering mark anywhere on the cover.';

    /**
     * How numbered volumes show their number: as the designer sees fit
     * (auto), or as the reader chose.
     */
    public const VOLUME_STYLE_AUTO = 'auto';
    private const VOLUME_STYLES = [
        'arabic' => 'as a plain Arabic numeral (1, 2, 3), with no "Book" or "Vol." label',
        'roman' => 'as a Roman numeral (I, II, III), with no "Book" or "Vol." label',
        'words' => 'written out in words in the book\'s own language (for example "Book One" in English or "Livro Um" in Portuguese)',
        'label' => 'as a short label with its numeral in the book\'s own language (for example "Vol. 1" or "Book 1" in English, "Livro 1" in Portuguese or "Tome 1" in French)',
        'series' => 'on one small line together with the series\' name (for example "The Expanse · 3")',
        'badge' => 'inside a small badge, roundel or seal that belongs to the design',
        'large' => 'as a large, bold graphic numeral that is part of the composition',
    ];

    /** A volume style the reader can choose, or auto. */
    public static function volumeStyle(mixed $value): string
    {
        return is_string($value) && isset(self::VOLUME_STYLES[$value]) ? $value : self::VOLUME_STYLE_AUTO;
    }

    /** @return list<string> every volume style, auto first */
    public static function volumeStyles(): array
    {
        return [self::VOLUME_STYLE_AUTO, ...array_keys(self::VOLUME_STYLES)];
    }

    /** How the volume's number is shown, in the style chosen, after "the volume's number"; '' for auto. */
    public static function volumeHow(string $style): string
    {
        return self::VOLUME_STYLES[$style] ?? '';
    }

    /** The line of an image prompt that numbers the volume, in the style chosen. */
    public static function volumeOn(string $style = self::VOLUME_STYLE_AUTO): string
    {
        $how = self::volumeHow($style);
        return $how === '' ? self::VOLUME_NUMBERS_ON
            : "Show the volume's number " . $how . ', the same way, in the same typeface and place, on every cover of the series.';
    }

    /**
     * The line about volume numbers in an image prompt: shown, left out, or
     * (a cover of one book beside covers chosen from the library) as those
     * covers show them.
     */
    public static function volumeLine(bool $volumeNumbers, bool $asReferences = false, string $style = self::VOLUME_STYLE_AUTO): string
    {
        return !$volumeNumbers ? self::VOLUME_NUMBERS_OFF : ($asReferences ? self::VOLUME_NUMBERS_AS_REFERENCES : self::volumeOn($style));
    }

    /** What the plan of a set is told about volume numbers. */
    public static function volumePlanLine(bool $volumeNumbers, string $style = self::VOLUME_STYLE_AUTO): string
    {
        if (!$volumeNumbers) {
            return 'Volume numbering: OFF. Do NOT number the volumes on the covers: set volumeMark to "none" and volumeText to "" for every cover.';
        }
        $how = self::volumeHow($style);
        return $how === '' ? 'Volume numbering: ON. Give each cover a consistent volume mark/numeral matching its position or series number.'
            : 'Volume numbering: ON. Give each cover its volume\'s number, from its position or series number, ' . $how
                . ', the same way on every cover; volumeText is exactly what is set on the cover.';
    }

    /**
     * A prompt kept with an earlier cover, without its volume numbers: for
     * a cover that has none, which follows that one's look.
     */
    public static function withoutVolumeNumbers(string $prompt): string
    {
        $numbered = array_map(static fn (string $style): string => self::volumeOn($style), self::volumeStyles());
        $prompt = str_replace([...$numbered, self::VOLUME_NUMBERS_AS_REFERENCES], self::VOLUME_NUMBERS_OFF, $prompt);
        return (string) preg_replace('/^(Series: .*?) #[0-9.]+$/m', '$1', $prompt);
    }

    /**
     * How the image model redraws a book's own cover, the first image
     * attached, in the style the reader asks for: the same cover in a new
     * treatment, not a new design. Nothing is researched for it.
     */
    public const RESTYLE = <<<'TEXT'
        You are an award-winning book-cover art director and illustrator. The first attached image is this book's current cover. Redraw it as a new edition of the same cover: keep its composition, framing, subject, imagery and the places of its words, and everything else the reader does not ask to change, so it is plainly the same cover; change its style, medium, finish, colour treatment and lettering as the reader asks below. Make it a flat, print-ready front cover filling the whole image edge to edge: not a mock-up, not a 3D book, no spine, no borders or margins around it.
        Set the title and the author's name exactly as given below, spelled correctly, where the current cover has them. Keep a subtitle shown on the original if supplied. Unless the reader asks to keep them, leave out taglines, reviews, award lines, publisher marks, prices and barcodes. Keep the series' name where the current cover shows it, and follow the line about volume numbers below.
        Within the original text positions, shape the lettering with the tools and forms of the new medium. Echo a specific contour or texture of the picture in the strokes. Match the series lettering where supplied. Honour any request to preserve existing type. Keep letters legible at thumbnail size, including all accents and punctuation.
        Draw it anew, at full quality, in the new style: remove print artifacts, stains and scan noise. Where the proportions asked for differ from the current cover's, recompose it to them, keeping every element of the composition.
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
                . match ($cohesion) {
                    self::COHESION_UNIFORM, 'lettering' => ', with the title and the author\'s name set in the same typefaces, sizes and places as far as this cover\'s composition allows',
                    'title' => ', with the title set in the same typeface, size and place as far as this cover\'s composition allows',
                    'author' => ', with the author\'s name set in the same typeface, size and place as far as this cover\'s composition allows',
                    default => '',
                }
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

    /**
     * How closely a set's covers resemble one another: 'collection' (same
     * editorial family, distinct covers), 'uniform' (one locked layout
     * system), one thing kept identical with the rest free (SHARED), or
     * 'free' (each cover its own design).
     */
    public static function cohesion(mixed $value, string $default = self::COHESION_COLLECTION): string
    {
        return is_string($value) && in_array($value, self::COHESIONS, true) ? $value : $default;
    }

    /** Whether the covers share only one thing, the rest of each cover free (SHARED). */
    public static function sharesOne(string $cohesion): bool
    {
        return isset(self::SHARED[$cohesion]);
    }

    /** Whether the set's other covers are drawn beside its first one: not when each cover is its own design. */
    public static function followsFirst(string $cohesion): bool
    {
        return $cohesion !== self::COHESION_FREE;
    }

    /** What every cover of a set keeps identical, in a unity that shares one thing, or ''. */
    public static function shares(string $cohesion): string
    {
        return self::SHARED[$cohesion]['shares'] ?? '';
    }

    /**
     * The visual unity in a few words, after "Cohesion mode:" or "Visual
     * unity:", for the themes, the review and the conversation.
     */
    public static function cohesionLine(string $cohesion): string
    {
        return match (true) {
            $cohesion === self::COHESION_COLLECTION => 'same collection (shared typographic family, artistic medium and visual finish, with distinct palettes, compositions and motifs per book)',
            $cohesion === self::COHESION_UNIFORM => 'uniform series (one locked layout grid, typography placement, technique and recurring element, with per-volume colour shifts and motifs)',
            $cohesion === self::COHESION_FREE => 'independent covers (each cover is its own design, sharing no typography, layout, palette or medium with the others)',
            default => 'one shared element (the covers share ' . self::SHARED[$cohesion]['shares'] . '; everything else is free: ' . self::SHARED[$cohesion]['free'] . ')',
        };
    }

    /** What the image prompt says of the set a cover belongs to, by its visual unity. */
    public static function unity(string $cohesion): string
    {
        if ($cohesion === self::COHESION_COLLECTION) {
            return self::COLLECTION;
        }
        if ($cohesion === self::COHESION_UNIFORM) {
            return self::SERIES;
        }
        if ($cohesion === self::COHESION_FREE) {
            return 'This cover is one of a set of covers designed together, but each one is its own design: it shares no typography, layout, palette or medium with the others. '
                . 'Make it a distinct, memorable cover built from its own story.';
        }
        return 'This cover is one of a set of covers designed together. The covers share ' . self::SHARED[$cohesion]['shares']
            . ', so the set is recognisable side by side on a shelf. Everything else is free: ' . self::SHARED[$cohesion]['free']
            . ', so each cover stands on its own as a distinct, memorable design with its own compositional archetype, colour ground and visual idea from its story.';
    }

    /**
     * What a cover drawn beside its set's first cover (attached) takes from
     * it, in a unity that shares one thing: that thing, and nothing else.
     */
    public static function drawSibling(string $cohesion, bool $first): string
    {
        $keep = self::SHARED[$cohesion];
        $other = array_filter([
            $cohesion !== 'palette' ? 'colours' : null,
            $cohesion !== 'technique' ? 'artistic medium' : null,
            !in_array($cohesion, ['lettering', 'title', 'author'], true) ? 'lettering' : null,
        ]);
        return "
The " . ($first ? 'first ' : '') . 'attached image is the first cover of this set, shown ONLY for what the covers share: ' . $keep['shares'] . '. Match exactly that. '
            . 'Do NOT copy anything else from it: not its composition, framing, camera angle, silhouette, layout or imagery' . ($other === [] ? '' : ', nor its ' . implode(', ', $other))
            . ". Build THIS book's cover fresh from its own planned scene, palette, composition and words above; " . $keep['free'] . '. ';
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
        'cubist' => 'Cubist art, fragmented geometric planes, several viewpoints at once and a restrained palette',
        'futurist' => 'Italian Futurist dynamism, speed lines, repeated motion, fractured light and energetic diagonal type',
        'memphis' => 'Memphis design, playful 1980s geometric shapes, squiggles, confetti patterns and clashing bright colours',
        'streetart' => 'street art and graffiti, layered spray paint, stencils, drips and bold urban lettering on a wall',
        'zine' => 'DIY punk zine, photocopied grain, ransom-note cut-out lettering, tape and stark black and white with one spot colour',
        'blackletter' => 'blackletter lettering, Fraktur or Textura display type with calligraphic weight and ornate capitals',
        'handlettered' => 'hand-lettered title, custom drawn or brush lettering woven into the artwork',
        'interlock' => 'interlocking display lettering, varying the width and height of words so adjacent contours nest into one compact silhouette with open counters',
        'modular' => 'a custom modular alphabet built from a small repeatable kit of arcs, wedges and bars found in the picture, with distinctive joins and clear glyph identities',
        'incised' => 'lapidary lettering, wedge serifs and fine V-cuts carved into a surface, the bevels catching the same raking light as the image',
        'uncial' => 'uncial manuscript lettering, broad-pen curves, rounded bowls and tapering hooks, with one initial continuing into an illustrated contour',
        'ligatures' => 'a bespoke set of ligatures and swash terminals, joining a natural pair of letters in the actual title and carrying the curve into a nearby edge',
        'brushscript' => 'gestural brush script, lively shifts of pressure and a dry trailing edge that repeats the gesture in the picture',
        'signpaint' => 'hand-painted shop-sign lettering with gently bowed baselines, confident thick-to-thin strokes and a narrow offset shadow keyed to the scene',
        'stencil' => 'custom stencil lettering, narrow bridges and clean cutaways aligned with the seams or gaps of the illustration',
        'materialtype' => 'letters made from a story-specific physical material, its fibres, particles or cracks forming the edges of solid readable strokes and spilling into the ground',
        'inflated' => 'soft inflated lettering under pressure, plump strokes gently denting one another, seams and highlights matching the scene',
        'ribbon' => 'lettering drawn as a continuous folded ribbon of even width, each turn revealing its reverse colour, with the same folds in the artwork',
        'monoline' => 'monoline lettering with open spacing, a single stroke width and precisely interrupted curves derived from the surrounding linework',
        'condensed' => 'extremely tall condensed lettering, narrow channels of light between long uprights, individually fitted to a vertical feature of the scene',
        'liquidmetal' => 'sculpted liquid chrome lettering with tapered points, curved reflective strokes and crisp silhouettes, reflecting the colours of the image',
        'didone' => 'high-contrast modern serif, vertical stress, swelling curves and fine unbracketed serifs, the thin strokes just strong enough for a thumbnail',
        'slab' => 'slab serif lettering, sturdy square feet and blunt stems interlocking with solid planes of colour',
        'reversecontrast' => 'reverse-contrast display lettering with heavy horizontal bars and light verticals, picking up the horizontal rhythms of the image',
        'extended' => 'ultra-wide low-profile letterforms with elongated crossbars and deep horizontal counters spanning the scene',
        'humanist' => 'humanist pen-built letters, asymmetric bowls, inclined stress and generous apertures that echo a natural gesture',
        'splitserif' => 'bifurcated Tuscan display letters with forked serifs, pinched waists and rhythmic scalloped edges matching the ornament',
        'copperplate' => 'pointed-pen copperplate script with an oblique slant, shaded downstrokes, fine returning loops and room for accents',
        'cordel' => 'Brazilian cordel chapbook lettering, irregular hand-cut capitals printed in dense black ink with small white gouge marks echoing the woodcut',
        'chalk' => 'hand-chalked strokes with dusty edges, pressure marks and finger-smudged shading, with dense bright centres',
        'marker' => 'quick chisel-tip marker lettering, a single writing angle, blunt starts and translucent overlaps over the artwork',
        'quill' => 'fine quill lettering with lively ink pools, slightly wandering baselines and delicate pen hatching that continues the illustration',
        'cartoon' => 'springy hand-drawn comic masthead lettering, bouncing baselines and inflated corners outlined with tapered black ink',
        'stitched' => 'thread-drawn lettering with satin stitches following each curve and a loose thread continuing a nearby contour',
        'blindemboss' => 'blind embossed title pressed into the surface in its own colour, sharply defined by broad side light and deep edge shadows',
        'foilstamp' => 'metallic leaf stamped into the title, flecks missing at the edges, warm and cool reflections tied to the art',
        'vine' => 'botanical lettering with stems branching at joins and leaves following the curves, preserving the original letter skeleton',
        'frosted' => 'frosted glass letters refracting the scene inside broad strokes, bright bevels and clear internal spaces',
        'fractured' => 'fractured lettering split by a fault line running through the artwork, slight offset of intact pieces and clear word silhouettes',
        'calligram' => 'a legible calligram, shaping the complete title to the silhouette of a motif from the story by varying word widths and baselines',
        'isometric' => 'isometric lettering with deep extruded sides acting as architecture for the scene, clean front faces and broad cast shadows',
        'outline' => 'hollow outline lettering with a calibrated double contour, allowing the scene to show through while staying legible',
        'typewriter' => 'mechanical monospaced typewriter characters, uneven ribbon ink and a slight misalignment repeated with a deliberate editorial rhythm',
        'dotmatrix' => 'dot matrix lettering built on a precise electronic display grid, with light falling off at the edges of each point',
        'psychetype' => 'liquid psychedelic poster lettering, swelling and curling around neighbouring shapes in a continuous contour with clearly separated words',
        'pulp' => 'vintage pulp paperback, bold painted illustration and punchy colours',
        'renaissance' => 'Italian Renaissance fine art, harmonious classical composition, soft sfumato modelling, linear perspective and rich tempera and oil pigments',
        'romantic' => 'Romantic-era landscape painting, the sublime in nature, vast skies, storm light and small human figures against wild scenery',
        'artscrafts' => 'Arts and Crafts movement, dense hand-drawn foliage patterns in the manner of William Morris, woodcut borders and honest handcrafted ornament',
        'miniature' => 'Persian and Mughal miniature painting, flat jewel-like colour, intricate patterned detail, gold accents and a raised, many-scened perspective',
        'tarot' => 'tarot card design, a symbolic central figure or emblem in an arched frame, esoteric symbols and a title banner',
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
        'engraving' => 'fine copperplate or wood engraving, dense cross-hatching and stippled line work like classic book illustration',
        'inkwash' => 'East Asian ink wash painting, expressive brush strokes, graded ink tones and generous empty paper',
        'mosaic' => 'mosaic of small stone, glass or gold tesserae with visible joints and a shimmering surface',
        'embroidery' => 'embroidery and needlework, stitched thread textures, satin and cross stitches on fabric',
        'marbled' => 'marbled paper, swirling combed ink patterns like antique bookbinding endpapers',
        'cyanotype' => 'cyanotype print, Prussian-blue photographic silhouettes of objects and plants on white paper',
        'comics' => 'comic-book and graphic-novel art, confident inked outlines, flat colour and clear-line storytelling',
        'manga' => 'manga illustration, expressive ink linework, screentone shading and dynamic energy',
        'pixel' => 'pixel art, a crisp low-resolution pixel grid and a limited retro video game palette',
        'airbrush' => 'airbrushed 1970s and 1980s illustration, smooth gradients, glossy highlights and luminous soft edges',
        'printmaking' => 'printmaking, woodcut, linocut or etching textures in limited colours',
        'screenprint' => 'silkscreen poster print, bold flat matte ink layers, subtle print grain and striking graphic silhouettes',
        'woodblock' => 'Japanese woodblock print, flat areas of colour and fine outlines',
        'risograph' => 'risograph print, grainy textures and overprinted spot colours',
        'folkart' => 'handcrafted folk art and woodcut storybook tradition with bold decorative motifs, naive charm and earthy pigments',
        'stainedglass' => 'luminous leaded stained-glass art with jewel-toned translucent facets and glowing backlit contrast',
        'scratchboard' => 'scratchboard, fine white strokes scraped through solid black ink, the same knife pressure shaping lettering edges and highlights',
        'clay' => 'hand-modelled clay relief, visible fingerprints, rounded cut edges and soft lateral light shared by the forms and their sculpted lettering',
        'lithograph' => 'colour lithography, flat interlocking silhouettes, waxy crayon shading, tusche washes and hand-drawn poster lettering printed on the same stones',
        'batik' => 'wax-resist batik on dyed cloth, fine veins of cracked wax and fluid unprinted lines linking the lettering to the textile pattern',
        'longexposure' => 'long-exposure photography, stationary details in focus and moving light trails tracing the path and stroke rhythm of the title',
        'diorama' => 'a photographed miniature stage built in forced perspective, tiny handmade scenery casting real shadows across freestanding letters at the same scale',
        'collage' => 'collage of cut paper, found images and textures',
        'papercut' => 'layered paper cut-out with soft shadows',
        'photographic' => 'art-directed photography or photographic montage',
        'cinematic' => 'cinematic, like a film still or poster with dramatic light',
        'botanical' => 'botanical or natural-history illustration, precise and delicate',
        'cartographic' => 'maps, charts and diagrams as the image',
        'centered' => 'a single central emblem or medallion, symmetrical and balanced, with the lettering arranged around it',
        'fullbleed' => 'a full-bleed illustrated scene filling the whole cover, with the lettering set into the scene',
        'macro' => 'an extreme close-up of one telling object or texture, boldly cropped by the edges of the cover',
        'silhouette' => 'a strong silhouette with figure-ground play and purposeful negative space',
        'doubleexposure' => 'double exposure, a silhouette filled with a second image such as a landscape or a city',
        'window' => 'a cut-out window: the image seen through a shape, a letterform, a keyhole or a circle on a plain ground',
        'pattern' => 'an all-over repeating pattern built from motifs of the book, with the lettering on a calm panel',
        'frame' => 'an ornamental frame or border around a central panel that holds the image and the words',
        'bands' => 'horizontal colour bands dividing the cover, with the title and the author in a band of their own',
        'split' => 'a split composition: two halves or panels that contrast with or mirror each other',
        'grid' => 'a grid of small panels or vignettes, each with its own object or scene',
        'bigtype' => 'oversized lettering filling most of the cover, cropped by the edges or interlocking with the image',
        'interleave' => 'interleave lettering and picture in depth, a foreground contour crossing one broad stroke and the next letter passing in front, preserving every identifying feature',
        'orbit' => 'an orbital layout in which the title follows a sweeping arc around an off-centre subject, with the author aligned to a tangent',
        'cascade' => 'a stepped composition, each phrase offset along the main diagonal of the action, staggered baselines creating a continuous reading path',
        'echo' => 'optical echo, one intact readable title with sliced, displaced fragments of its outer contours fading into an abstract rhythm towards the edges',
        'negative' => 'figure-ground reversal, open space between two illustrated shapes forming a recognisable part of the title, the remaining letters completing the silhouette',
        'fold' => 'one sharp fold across the picture changing the perspective of both the image and a word as it turns the corner, viewed as a flat graphic composition',
        'aerial' => 'a bird\'s-eye view looking straight down, with strong map-like geometry',
        'horizon' => 'a wide landscape with a low horizon and a vast sky or sea, the figures small',
        'portrait' => 'a striking portrait, a face or bust as the focal point, strongly lit and cropped',
        'stilllife' => 'a still life: a few telling objects from the story arranged on a surface and carefully lit',
        'minimal' => 'minimalist, one strong idea and generous empty space',
        'abstract' => 'abstract shapes and fields of colour',
        'surreal' => 'surreal, dreamlike juxtapositions',
        'playful' => 'playful and whimsical',
        'pastel' => 'a soft pastel palette, light and airy',
        'monochrome' => 'monochrome, one colour or black and white',
        'neon' => 'neon glow and synthwave colours',
        'fluoro' => 'fluorescent spot inks against dense black, hard-edged flat colour with a single electric accent cutting across image and type',
        'mineral' => 'a geological palette, a single mineral hue shifting from translucent crystals to opaque powdered pigment, vein patterns crossing the ground',
        'darkacademia' => 'dark academia: old libraries, candlelight, worn leather and deep browns, greens and burgundy',
        'ethereal' => 'ethereal and dreamlike: soft glowing light, haze, translucent layers and luminous highlights',
        'celestial' => 'celestial: stars, moons, constellations and astronomical charts in deep night blue and gold',
        'duotone' => 'duotone, the image printed in two strong ink colours',
        'earthy' => 'an earthy palette of ochre, terracotta, olive, clay and warm sand',
        'jeweltones' => 'rich jewel tones of emerald, sapphire, ruby and amethyst with gold accents',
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

    /** What the research on a book tells the art director who will design its cover, spoiler-free. */
    public const BRIEF_POINTS = <<<'TEXT'
        - genre, subgenre, cultural context and readership;
        - central tension or emotional paradox: the thematic friction or irony at the heart of the book that a brilliant cover could distil into one visual idea, spoiler-free;
        - setting and sensory atmosphere: exact period, place, architecture, weather, light quality and tactile world;
        - six or more clearly different, concrete visual hooks across varied scales from different parts of the book (never one favourite, so each cover can take its own): e.g. an intimate everyday object or artifact, a tactile material or surface, an architectural or natural space, a weather or lighting phenomenon, a geometric/graphic pattern or diagram rooted in the story, a human gesture or character role (never by fate), and an unexpected symbolic detail from deeper in the book;
        - tired visual clichés to avoid: how covers of this book and its genre usually look, so the art director can ban them;
        - typographic and editorial voice: identify concrete shapes, tools, rhythms or materials from this book that could inform the structure of its letters. Distinguish design ideas from story facts.
        Never mention the ending, twists, deaths, secret identities or late events. If the web has nothing on this book, work from its metadata and say less rather than invent.
        TEXT;

    /**
     * Instructions for the research that comes before the drawing: from
     * what the AI knows of a well-known book, which is quicker, and on the
     * web only for a book it is not sure of.
     */
    public const BRIEF_INSTRUCTIONS = "You write the research brief for the art director who will design a book's cover.\n"
        . "First decide honestly whether you know this very book well from your own knowledge: its story, setting, period, tone and characters, with certainty and without mixing it up with another book of a similar title or by the same author. "
        . "Classics and widely read or much-discussed books usually are. When you do, write the brief from what you know and do NOT search the web: it only slows the cover down.\n"
        . "Search the web only when you are not sure: a book that may be newer than what you know, an obscure, little-known, small-press or self-published book, or one whose content you cannot recall with confidence. "
        . "Then search for this book (the publisher's and author's pages, reviews, library and bookseller records, interviews), and never fill the gaps with guesses.\n"
        . "Return only JSON matching the schema. brief is written in English, 8 to 12 crisp, concrete lines:\n" . self::BRIEF_POINTS . "\n"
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
    public static function planReferences(array $references, string $cohesion = self::COHESION_UNIFORM, bool $volumeNumbers = true,
        string $volumeStyle = self::VOLUME_STYLE_AUTO): string
    {
        $how = self::volumeHow($volumeStyle);
        $numbering = !$volumeNumbers
            ? "Do NOT number the new covers (set volumeMark to \"none\" and volumeText to \"\" for every cover), and set only the title, subtitle if needed, and author's name (plus series name only if they show it). "
            : ($how === '' ? "Continue their numbering for the new books, in the same style, from each book's number in the series, and set the same kinds of words they show (the series' name, for example) and no others. "
                : "Number the new books from each book's number in the series, " . $how . ", and set the same kinds of words they show (the series' name, for example) and no others. ");
        if (self::sharesOne($cohesion)) {
            return "The attached images are " . self::referencesWhat($references) . ", chosen as the look of what the covers share, in this order:\n"
                . self::referenceList($references)
                . 'Read them closely and write into the plan exactly how they show ' . self::SHARED[$cohesion]['shares'] . '. Take nothing else from them: ' . self::SHARED[$cohesion]['free'] . '. '
                . $numbering . "\n";
        }
        if ($cohesion === self::COHESION_COLLECTION || $cohesion === self::COHESION_FREE) {
            return "The attached images are " . self::referencesWhat($references) . ", chosen as the editorial voice every new cover must belong to, in this order:\n"
                . self::referenceList($references)
                . "Read them closely to capture the collection's shared letter construction, author treatment, artistic medium, visual finish, margin discipline and level of restraint—write those into concept, typography, layout, technique, recurringElement and volumeMark. "
                . $numbering
                . "Give each new book a distinct colour emphasis within the chosen palette (harmonious with the attached covers' finish and saturation), fresh composition and story-specific motif.\n";
        }
        return "The attached images are " . self::referencesWhat($references) . ", chosen as the look every new cover must keep, in this order:\n"
            . self::referenceList($references)
            . "Base the plan on them instead of inventing a system. Read them closely and write in concept, typography, layout, palette, technique, recurringElement and volumeMark exactly what they show: "
            . "the construction of repeated letters, characteristic cuts and joins, author signature, title zone and reflow across different word lengths, the typefaces, weights, case, sizes, colours and places of the title, the author's name, the series' name and the volume mark; the grid and margins; the colours; the image-making technique and its finish; the element they repeat; and how each volume is numbered or marked. "
            . $numbering
            . "The direction, the style asked for and the notes only shape each new cover's motif, within that system.\n";
    }

    /**
     * What the image model makes of the covers the reader chose from the
     * library, attached to the request in this order.
     *
     * @param list<array{title: string, seriesIndex: ?float}> $references
     */
    public static function drawReferences(array $references, int $pasted = 0, string $cohesion = self::COHESION_UNIFORM, bool $volumeNumbers = true,
        string $volumeStyle = self::VOLUME_STYLE_AUTO): string
    {
        $which = $pasted === 0 ? 'The attached images are' : 'The first ' . count($references) . ' attached images are';
        $how = self::volumeHow($volumeStyle);
        $numbering = !$volumeNumbers ? 'do NOT add any volume number or numeral to the cover, and show only this book\'s own words. '
            : ($how === '' ? "mark the volume as they do, continuing their numbering with this book's own number, and show the same kinds of words they show and no others. "
                : "show this book's own number " . $how . ', and show the same kinds of words they show and no others. ');
        if (self::sharesOne($cohesion)) {
            return "\n" . $which . ' ' . self::referencesWhat($references) . ", chosen as the look of what this cover shares with them:\n"
                . self::referenceList($references)
                . 'Match exactly ' . self::SHARED[$cohesion]['shares'] . ', as they show it; ' . $numbering
                . 'Do NOT copy anything else from them, not their composition, framing, imagery or layout: ' . self::SHARED[$cohesion]['free'] . ". Do not copy any attached cover's title or image.\n";
        }
        if ($cohesion === self::COHESION_COLLECTION || $cohesion === self::COHESION_FREE) {
            return "\n" . $which . ' ' . self::referencesWhat($references, 'collection') . ", chosen as the editorial voice this cover belongs to:\n"
                . self::referenceList($references)
                . "Draw this book's cover as a distinct companion from the same publishing collection: match the attached covers' letter shapes, distinctive strokes, author treatment, artistic medium and visual finish; "
                . $numbering
                . "Use this cover's own planned palette, fresh composition and story-specific motif. Do not copy any attached cover's title or image.\n";
        }
        return "\n" . $which . ' ' . self::referencesWhat($references) . ", chosen as the look this cover must keep:\n"
            . self::referenceList($references)
            . "Draw this book's cover as one more volume of that series: set its words in exactly the same typefaces, weights, case, letter-spacing, relative sizes, colour roles and places as the attached covers' words; "
            . 'keep the same layout grid, palette, illustration technique, recurring graphic element, framing and level of detail; '
            . $numbering
            . "Retain distinctive letter shapes and author signature. Fit this title inside their title area. Follow the colour roles across the examples, varying the volume accent when they do. Build a fresh motif from this story. Do not copy any attached cover's title or image.\n";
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
     * AI from the books, each its own art-directed idea, before any of them is
     * drawn. For a single book, each theme is a complete art-director blueprint
     * (concept, composition, typography, palette, technique and drawable scene);
     * for a series' sets, each theme defines the set's shared conceptual lens
     * and visual identity before coverPlan plans every volume.
     */
    public const THEMES_INSTRUCTIONS = <<<'TEXT'
        You are the art director of these book covers, aiming for museum- and bookstore-worthy design craft. Before any cover is drawn, design the concepts of the covers the app is about to draw at the same time: one complete visual blueprint per version for a single book; for a set of books, one identity per set within the chosen cohesion mode.
        Every theme must be an unexpected, sharp graphic idea rooted in the book's central tension, world, symbols, period, atmosphere and voice. Build deeply from the research brief and the books' details, never from a formula, and ban every cliché listed in the research or genre tropes.
        Vary all unlocked choices across versions (or sets) and against the history, including the construction of the lettering and its relationship to the image. An explicit style, series rule or reference takes priority over variety.
        - Never build two themes on the same central motif, and avoid returning to the central motif, compositional archetype or lettering of a theme already drawn—even under another name, from another angle or in another style.
        - When designing multiple versions for one book, diverge across ALL FOUR axes at once: (1) central subject/metaphor drawn from a different hook in the research brief, (2) compositional archetype and vantage point (e.g. typographic-dominant vs. extreme macro crop vs. architectural scale vs. conceptual visual pun vs. asymmetric colour-field—only as examples and never as a menu), (3) typography architecture and text placement, and (4) lighting and colour ground (e.g. high-key light ground vs. nocturnal dark vs. vivid flat spot colours).
        When choosing themes for a set of books:
        - In collection mode, each theme defines a shared alphabet, author treatment, artistic medium and conceptual thread so the books clearly belong to the same publishing house while each volume gets its own distinct compositional archetype, colour ground and visual metaphor.
        - In uniform mode, each theme defines one memorable, inventive graphic architecture shared across every volume, with intentional per-volume colour shifts and story-specific imagery.
        - When the covers share one element only, each theme defines the set's conceptual thread and how that element ties the books together, while every other choice stays each book's own. With independent covers, each theme is a conceptual thread only.
        Priority of choices: the reader's notes come first; then attached reference images, chosen style tags and covers chosen from the library.
        - When the reader chose style tags, honour and fuse EVERY chosen tag visibly into concrete typography, medium/brushwork, lighting and colour choices—never stay silent about technique or palette just because tags were chosen, and never drop a tag when contrasting tags are combined.
        - Only when the reader chose covers from the library as the look to match do technique and palette defer to those attached covers; in that case focus your design on the central image, motif and composition (and write "follow the attached library covers" for technique/palette when those fields are present).
        - When no style tags, reference images or library covers were chosen, invent a distinct, authentic image-making medium, surface finish and colour sensibility tailored to the book's world and distinct from the other versions'.
        Return only JSON matching the schema, with exactly the number of themes asked for:
        - name: two to five words naming the concept, in the reader's language, shown to the reader under the cover.
        - idea: in English, one or two crisp sentences naming the central subject and conceptual hook (and, for a series set, the set's defining letter construction, layout principle and what changes from volume to volume, within the selected cohesion mode).
        When the schema also asks for single-cover blueprint fields, write each concretely in English for an illustrator and image model (positive visual specifics only—never repeat negative cliché lists):
        - composition: the exact compositional archetype, camera vantage point, focal scale, cropping, negative space and where title, subtitle (if any) and author sit relative to the artwork.
        - typography: lead with the two defining letter features and their origin in the art. Specify hierarchy, line breaks, case, scale, spacing, colour and the author's treatment. With library covers chosen, leave type design to them.
        - interaction: specify the single visible meeting of title and image. With library covers chosen, only direct the artwork around their existing lettering and layout.
        - palette: 2 to 4 exact colours with hex codes and roles, dominant ground value (dark, light or vibrant), light source direction and tonal contrast.
        - technique: exact image-making medium, surface finish and concrete fusion of every chosen style tag (or "follow the attached library covers" when library covers govern the look).
        - scene: a short, self-contained visual brief describing the finished image, its focal action, textures and use of space. Leave room for the planned words.
        TEXT;
    public const MAX_THEME_NAME = 80;
    public const MAX_THEME_IDEA = 1200;
    public const MAX_THEME_FIELD = 1200;
    /** The names of the themes drawn before, which new ones must not repeat, the newest this many. */
    public const MAX_THEMES_DRAWN = 24;
    /** What a cover drawn from a simple theme makes of the research: the theme's subject, not the research's best-known motif. */
    public const THEME_LEADS = 'This theme decides the central image and composition of this version: build it on the theme\'s own subject, and take from the research brief only what serves that subject, not its other motifs.';
    /** How much of each theme drawn before the new ones read, enough for its central subject. */
    public const MAX_DRAWN_IDEA = 280;
    /** Optional single-cover art-director blueprint fields carried on a rich theme. */
    private const THEME_BLUEPRINT_FIELDS = ['composition', 'typography', 'interaction', 'palette', 'technique', 'scene'];

    /**
     * The themes drawn before as a request sends them: a name, or a name and
     * its idea and the relevant design decisions, cut to size; the newest MAX_THEMES_DRAWN, each once.
     *
     * @return list<array{name: string, idea: string, composition?: string, typography?: string, interaction?: string}>
     */
    public static function drawnThemes(mixed $drawn): array
    {
        $themes = [];
        foreach (is_array($drawn) ? $drawn : [] as $theme) {
            $name = is_string($theme) ? $theme : (is_array($theme) && is_string($theme['name'] ?? null) ? $theme['name'] : '');
            $name = trim(mb_substr($name, 0, self::MAX_THEME_NAME));
            if ($name === '') {
                continue;
            }
            $entry = ['name' => $name, 'idea' => ''];
            foreach (['idea' => self::MAX_DRAWN_IDEA, 'composition' => 160, 'typography' => 160, 'interaction' => 160] as $field => $limit) {
                $value = is_array($theme) && is_string($theme[$field] ?? null) ? $theme[$field] : '';
                $value = trim((string) preg_replace('/\s+/u', ' ', $value));
                if ($value !== '') {
                    $entry[$field] = mb_strlen($value) > $limit ? rtrim(mb_substr($value, 0, $limit - 1)) . '…' : $value;
                }
            }
            $key = mb_strtolower($name);
            // A name-only entry from an older client must not erase a complete design.
            if (isset($themes[$key]) && $entry === ['name' => $name, 'idea' => '']) {
                continue;
            }
            unset($themes[$key]);
            $themes[$key] = $entry;
            if (count($themes) > self::MAX_THEMES_DRAWN) {
                unset($themes[array_key_first($themes)]);
            }
        }
        return array_values($themes);
    }

    /**
     * What the themes read of the themes drawn before, which new ones must
     * not repeat.
     *
     * @param list<array{name: string, idea: string, composition?: string, typography?: string, interaction?: string}> $drawn
     * @return list<string>
     */
    public static function drawnLines(array $drawn): array
    {
        if ($drawn === []) {
            return [];
        }
        $lines = ['', 'Themes already drawn, not to repeat: each new theme takes a central subject, composition and treatment unlike all of these:'];
        foreach ($drawn as $theme) {
            $line = '- ' . $theme['name'] . ($theme['idea'] === '' ? '' : ': ' . $theme['idea']);
            foreach (['composition' => 'Composition', 'typography' => 'Typography', 'interaction' => 'Lettering and image'] as $field => $label) {
                if (($theme[$field] ?? '') !== '') {
                    $line .= ' [' . $label . ': ' . $theme[$field] . ']';
                }
            }
            $lines[] = $line;
        }
        return $lines;
    }

    /**
     * A theme as the AI chose it, or as the page sends it back with a cover,
     * cut to size; null when it is not one. Preserves optional single-cover
     * art-director blueprint fields when present.
     *
     * @return array{name: string, idea: string, composition?: string, typography?: string, interaction?: string, palette?: string, technique?: string, scene?: string}|null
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
        $clean = ['name' => $name, 'idea' => $idea];
        foreach (self::THEME_BLUEPRINT_FIELDS as $field) {
            if (is_string($theme[$field] ?? null)) {
                $value = trim(mb_substr($theme[$field], 0, self::MAX_THEME_FIELD));
                if ($value !== '') {
                    $clean[$field] = $value;
                }
            }
        }
        return $clean;
    }

    /** Whether a theme carries a concrete single-cover art-director blueprint beyond a short idea. */
    public static function isRichTheme(?array $theme): bool
    {
        if ($theme === null) {
            return false;
        }
        foreach (self::THEME_BLUEPRINT_FIELDS as $field) {
            if (($theme[$field] ?? '') !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * What the image prompt reads for a single book when the art director wrote
     * a full visual blueprint on the theme: concrete scene first, then
     * composition, typography, palette/lighting and medium/finish.
     *
     * @param array<string, string> $theme as theme() gives it
     * @return list<string>
     */
    public static function themeLines(array $theme, bool $hasReferences = false): array
    {
        $lines = ['', $hasReferences
            ? 'Art direction for this cover (its visual concept and composition; match the attached library covers for medium, finish and type family):'
            : 'Art direction for this cover:'];
        if (($theme['scene'] ?? '') !== '') {
            $lines[] = 'Scene to create: ' . $theme['scene'];
        }
        $lines[] = 'Core concept: ' . $theme['idea'];
        if (($theme['composition'] ?? '') !== '') {
            $lines[] = 'Composition & layout: ' . $theme['composition'];
        }
        if (($theme['typography'] ?? '') !== '' && !$hasReferences) {
            $lines[] = 'Typography: ' . $theme['typography'];
        }
        if (($theme['interaction'] ?? '') !== '') {
            $lines[] = 'Lettering and image: ' . $theme['interaction'];
        }
        if (($theme['palette'] ?? '') !== '' && !$hasReferences) {
            $lines[] = 'Palette & lighting: ' . $theme['palette'];
        }
        if (($theme['technique'] ?? '') !== '' && !$hasReferences) {
            $lines[] = 'Medium & finish: ' . $theme['technique'];
        }
        return $lines;
    }

    /**
     * The themes of an answer, as many as were asked for at most; null
     * when there are none.
     *
     * @return list<array{name: string, idea: string, composition?: string, typography?: string, interaction?: string, palette?: string, technique?: string, scene?: string}>|null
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

    public static function themesSchema(bool $sets = false): array
    {
        $fields = $sets ? ['name', 'idea'] : ['name', 'idea', ...self::THEME_BLUEPRINT_FIELDS];
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'themes' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => array_fill_keys($fields, ['type' => 'string']),
                    'required' => $fields,
                ]],
            ],
            'required' => ['themes'],
        ];
    }

    /** Instructions for planning a curated collection: shared editorial voice, distinct covers. */
    public const PLAN_COLLECTION_INSTRUCTIONS = <<<'TEXT'
        You are an acclaimed literary art director planning a curated collection of book covers as a whole, before any cover is drawn. Think of how the finest publishing imprints design a collection: side by side on a shelf, the books unmistakably belong to the same editorial house through their typographic voice, artistic medium, visual finish and craft—yet each cover is a striking, individual piece of graphic design with its own compositional archetype, its own colour emphasis and its own unforgettable visual idea.
        Plan the entire set together first, choreographing bold shelf contrast across all the books:
        - Keep two recognisable lettering features and the treatment of the author across volumes. Fit the shortest and longest titles first. Vary the reading path, focal silhouette and colour emphasis from one book to the next within this identity. A common ground can stay when integral to the concept or requested.
        - Never design a rubber-stamp template where one central object swaps out on the same backdrop.
        - Follow the direction, the style tags asked for and the reader's notes, and build deeply on the research about each book. When multiple style tags are combined, weave EVERY chosen tag unmistakably into the plan—giving each style a clear role across typography, composition, technique and palette so contrasting styles fuse into an unexpected, cohesive hybrid rather than cancelling each other out. Let the chosen styles, notes and book research completely dictate the aesthetic, medium and surface finish without imposing any unrequested default look.
        Return only JSON matching the schema. Write in English, except the words set on the covers (use concrete, positive drawable specifics—never repeat negative cliché lists inside cover descriptions):
        - concept: the collection's shared visual voice and thematic thread.
        - shelfArc: how the covers converse side by side on a shelf—explicitly mapping how dominant background colour/value (dark/light/vivid), compositional archetype, scale, vantage point and mood shift from book to book so no two neighbours repeat the same silhouette or framing.
        - typography: the shared alphabet's distinctive contours, stroke endings and spacing, the relationship of title, subtitle and author, and the line-breaking principle. Keep the family unmistakable while letting placement and scale adapt to the image.
        - layout: the shared compositional discipline—margin rhythm, visual balance and text-image interplay—while explicitly giving each book its own layout structure rather than one locked slot.
        - palette: the collection's shared colour philosophy—saturation level, lighting/tonal mood and how each book's own distinct dominant palette harmonises on a shelf through carefully chosen differences.
        - technique: the shared image-making medium and surface finish that concretely realise and fuse all chosen styles and suit the books.
        - recurringElement: a subtle unifying graphic signature if fitting (a thin rule, small mark or margin rhythm), or "none" when typography and medium alone carry the unity best.
        - volumeMark: follow the volume numbering instruction below; set to "none" unless volume numbering is requested.
        - covers: include an interaction in each entry explaining how this title meets this picture. Provide one entry per book, in the order given, with its bookId; the exact words set on it (titleText, subtitleText, authorText, volumeText; an empty string where there are none, and always "" for volumeText when volume numbering is off), keeping each book's spelling; palette (this book's own 2 to 4 colours with hex codes and roles, with a distinct colour emphasis within the shared palette logic); composition (this cover's specific compositional archetype, vantage point, cropping, negative space and exact placement of title and author—deliberately unlike its neighbours); motif (this book's own sharp, spoiler-free conceptual hook from its story); and scene (a concise visual brief for this image, adapting depth cues to the medium: concrete foreground/midground/background elements, lighting direction, textures, focal object or gesture and how the lettering physically integrates into the artwork).
        TEXT;

    /** Instructions for planning a uniform series: one locked visual architecture, distinct per-volume accents and imagery. */
    public const PLAN_INSTRUCTIONS = <<<'TEXT'
        You are the art director of a book series' covers. Before any cover is drawn, plan one unified visual system for this set, and each cover's words, colour accent, internal framing, motif and concrete visual scene, so that every cover is unmistakably part of the same matching set on a shelf. Follow the direction, the style tags asked for and the reader's notes, and build deeply on the research about each book. When multiple style tags are combined, weave EVERY chosen tag unmistakably into the plan—giving each style a clear role across typography, composition, technique and palette so contrasting styles fuse into an unexpected, cohesive hybrid rather than cancelling each other out. Let the chosen styles, notes and book research completely dictate the aesthetic, medium and surface finish without imposing any unrequested default look.
        Unified does not mean monotonous or lazy: keep the architecture locked (typography, text placement, grid, medium and recurring element), while giving the set real shelf life through intentional per-volume colour shifts and genuinely inventive, story-specific imagery that plays boldly with scale, vantage point and depth inside the layout—never merely pasting different small icons into the exact same blank centre.
        Return only JSON matching the schema. Write in English, except the words set on the covers (use concrete, positive drawable specifics—never repeat negative cliché lists inside cover descriptions):
        - concept: the set's shared visual idea and graphic architecture.
        - shelfArc: how the series evolves visually from volume to volume on a shelf—how the volume-specific colour shifts, vantage points, visual motifs and tonal mood progress across the books so the set feels curated rather than repetitive.
        - typography: a repeatable drawing specification for the title, subtitle, author's name and any requested volume mark. Lock the defining strokes, joins, spacing, case, colour logic, relative sizes and anchors. Design for the shortest and longest titles together. Give a rule for wrapping longer titles within the same zone without squeezing, losing words or moving the author.
        - layout: the locked grid: where the type sits, where the image sits, the margins and the framing.
        - palette: the shared palette architecture with hex codes—which anchor colours stay constant (such as background and text tones) and which dominant or accent colour shifts intentionally from volume to volume.
        - technique: the image-making medium and surface finish that concretely realise and fuse all chosen styles and suit the books.
        - recurringElement: the graphic element every cover repeats.
        - volumeMark: follow the volume numbering instruction below; set to "none" unless volume numbering is requested.
        - covers: include an interaction in each entry explaining how this title meets this picture. Provide one entry per book, in the order given, with its bookId; the exact words set on it (titleText, subtitleText, authorText, volumeText; an empty string where there are none, and always "" for volumeText when volume numbering is off), keeping each book's spelling and using the shared wrapping rule; palette (this volume's exact colours with hex codes, applying the set's shared anchor colours plus this volume's distinct dominant/accent colour); composition (how this volume's illustration inhabits and plays with the locked grid—scale, vantage point, cropping and depth, deliberately varied from the other volumes); motif (its own sharp, spoiler-free visual metaphor from its story); and scene (a concise visual brief for this image, adapting depth cues to the medium: concrete subjects, lighting, textures, foreground/background depth and how the artwork meets the locked typography and frame).
        Only the words, the motif, the scene, the volume's colour shift, the internal framing of the illustration and (when requested) the volume mark change from cover to cover; the type treatment, its sizes and places, the grid, the technique and the recurring element stay locked.
        TEXT;

    /**
     * Instructions for planning a set whose covers share one thing (SHARED)
     * or nothing (free): %SHARES% and %FREE% are filled in by planInstructions().
     */
    private const PLAN_SHARED_INSTRUCTIONS = <<<'TEXT'
        You are an acclaimed literary art director planning a set of book covers as a whole, before any cover is drawn. %SHARES%
        Plan the entire set together first, choreographing bold shelf contrast across all the books:
        - No two books in the set may share the same compositional archetype, camera vantage point, silhouette or dominant background hue/value, unless that is what the covers share. Alternate background values (dark, light, vibrant) across adjacent books so they never blur into copies.
        - Follow the direction, the style tags asked for and the reader's notes, and build deeply on the research about each book. When multiple style tags are combined, weave EVERY chosen tag unmistakably into the plan—giving each style a clear role across typography, composition, technique and palette so contrasting styles fuse into an unexpected, cohesive hybrid rather than cancelling each other out. Let the chosen styles, notes and book research completely dictate the aesthetic, medium and surface finish without imposing any unrequested default look.
        Return only JSON matching the schema. Write in English, except the words set on the covers (use concrete, positive drawable specifics—never repeat negative cliché lists inside cover descriptions):
        - concept: the set's thematic thread, and what ties the covers together on a shelf.
        - shelfArc: how the covers converse side by side on a shelf—what stays identical and how composition, colour ground, medium and mood change from book to book.
        - typography: specify the defining strokes, spacing, case, scale, colour logic, position and reflow of just the lettering the reader locked. Describe any unshared lettering separately in each cover's composition, including how its forms derive from the art. Include the volume mark only if requested.
        - layout: when the covers share a frame or a place for the words, the exact frame or grid; otherwise "varies per cover" and the principle.
        - palette: when the covers share the palette, the exact colours with hex codes and their roles; otherwise the principle, with each book's own colours in its cover entry.
        - technique: when the covers share the artistic medium, the exact medium and surface finish; otherwise "varies per cover", and each cover's scene names its own medium and finish.
        - recurringElement: what every cover shares, in one precise line, or "none" when they share nothing.
        - volumeMark: follow the volume numbering instruction below; set to "none" unless volume numbering is requested.
        - covers: include an interaction in each entry explaining how this title meets this picture. Provide one entry per book, in the order given, with its bookId; the exact words set on it (titleText, subtitleText, authorText, volumeText; an empty string where there are none, and always "" for volumeText when volume numbering is off), keeping each book's spelling; palette (this book's own 2 to 4 colours with hex codes and roles, or the shared palette when the covers share it); composition (this cover's specific compositional archetype, vantage point, cropping, negative space and exact placement of the words it does not share—deliberately unlike its neighbours); motif (this book's own sharp, spoiler-free conceptual hook from its story); and scene (a concise visual brief for this image, adapting depth cues to the medium: concrete foreground/midground/background elements, lighting direction, textures, the medium and finish when the covers do not share them, and how the lettering integrates into the artwork).
        TEXT;
    public const MAX_PLAN_FIELD = 1500;

    /** How the plan of a set is made, by its visual unity. */
    public static function planInstructions(string $cohesion): string
    {
        if ($cohesion === self::COHESION_COLLECTION) {
            return self::PLAN_COLLECTION_INSTRUCTIONS;
        }
        if ($cohesion === self::COHESION_UNIFORM) {
            return self::PLAN_INSTRUCTIONS;
        }
        $shares = $cohesion === self::COHESION_FREE
            ? 'The reader chose independent covers: each cover is its own design, sharing no typography, layout, palette or medium with the others, so make every cover a striking, individual piece of graphic design with its own compositional archetype, colour ground and visual idea from its story.'
            : 'The reader chose exactly what the covers share: ' . self::SHARED[$cohesion]['shares'] . '. Keep that identical on every cover, described so precisely that two illustrators would match it. '
                . 'Everything else is free: ' . self::SHARED[$cohesion]['free'] . '. Use that freedom boldly: each cover is a striking, individual piece of graphic design with its own compositional archetype, colour ground and visual idea from its story, and the one shared element is what ties the set together on a shelf.';
        return str_replace('%SHARES%', $shares, self::PLAN_SHARED_INSTRUCTIONS);
    }

    /**
     * A plan as the page sends it back with each cover, with only the
     * fields it may have and each text cut to size; null when it is not one.
     *
     * @return array{concept: string, shelfArc: string, typography: string, layout: string, palette: string, technique: string, recurringElement: string, volumeMark: string,
     *     covers: list<array{bookId: string, titleText: string, subtitleText: string, authorText: string, volumeText: string, palette: string, composition: string, motif: string, scene: string, interaction?: string}>}|null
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
            foreach (['titleText', 'subtitleText', 'authorText', 'volumeText', 'palette', 'composition', 'motif', 'scene'] as $field) {
                $entry[$field] = $text($cover[$field] ?? null);
            }
            // Older plans have no interaction. Keep their original shape when reopened.
            $interaction = $text($cover['interaction'] ?? null);
            if ($interaction !== '') {
                $entry['interaction'] = $interaction;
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
     * What the image prompt says of this book's cover in the set's plan:
     * this cover's concrete blueprint FIRST so the image model prioritises
     * its own scene, composition and palette, then the shared system.
     *
     * @param array<string, mixed> $plan as plan() gives it
     * @return list<string>
     */
    public static function planLines(array $plan, string $bookId, string $cohesion = self::COHESION_UNIFORM, bool $volumeNumbers = true): array
    {
        return [...self::planCoverLines($plan, $bookId, $volumeNumbers), ...self::planSetLines($plan, $cohesion, $volumeNumbers)];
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
        if ($cohesion !== self::COHESION_UNIFORM && !$collection) {
            return self::planSharedLines($plan, $cohesion, $volumeNumbers);
        }
        $lines = ['', $collection
            ? 'The editorial plan for this collection\'s covers, made before any of them was drawn; every cover shares the collection\'s typographic voice, medium and finish while keeping its own planned scene, palette, composition and motif:'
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
     * The plan's part every cover shares, when they share one thing or
     * nothing: the rest is each cover's own, as planned for it.
     *
     * @return list<string>
     */
    private static function planSharedLines(array $plan, string $cohesion, bool $volumeNumbers): array
    {
        $lines = ['', $cohesion === self::COHESION_FREE
            ? 'The plan of this set\'s covers, made before any of them was drawn; each cover is its own design, as planned for it:'
            : 'The plan of this set\'s covers, made before any of them was drawn. Every cover shares ' . self::SHARED[$cohesion]['shares'] . ', exactly as written here; everything else is its own, as planned for it:',
            'Concept: ' . $plan['concept'],
        ];
        if (($plan['shelfArc'] ?? '') !== '') {
            $lines[] = 'Shelf rhythm across the set: ' . $plan['shelfArc'];
        }
        array_push($lines,
            'Typography: ' . $plan['typography'],
            'Layout: ' . $plan['layout'],
            'Palette: ' . $plan['palette'],
            'Technique: ' . $plan['technique'],
            'Shared element: ' . $plan['recurringElement'],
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
                if (($cover['scene'] ?? '') !== '') {
                    $lines[] = 'Scene to create: ' . $cover['scene'];
                }
                if (($cover['palette'] ?? '') !== '') {
                    $lines[] = 'Palette for this cover: ' . $cover['palette'];
                }
                if (($cover['composition'] ?? '') !== '') {
                    $lines[] = 'Composition for this cover: ' . $cover['composition'];
                }
                $lines[] = 'Motif: ' . $cover['motif'];
                if (($cover['interaction'] ?? '') !== '') {
                    $lines[] = 'Lettering and image: ' . $cover['interaction'];
                }
            }
        }
        return $lines;
    }

    public static function planSchema(): array
    {
        $strings = static fn (array $names): array => array_fill_keys($names, ['type' => 'string']);
        $cover = ['bookId', 'titleText', 'subtitleText', 'authorText', 'volumeText', 'palette', 'composition', 'motif', 'scene', 'interaction'];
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
        - Typography: check legibility at thumbnail size as well as full size. Flag clipped, obscured or unreadable words. When a specific lettering interaction or distinctive construction is prescribed, flag a clear omission such as a detached default caption replacing that design. State the missing stroke, shape or spatial relationship in the fix and how to restore it while keeping the words readable. Respect intentional simplicity, typography-only art, controlled overlaps, reflow within the title zone, reader changes and the reference constraints. Never retry for taste alone.
        - Gross defects: obvious artifacts, malformed hands, faces or bodies, melted or broken shapes, smudges, seams, an unintended border or frame, a mock-up or 3D book instead of a flat cover, or an image that does not fill the frame.
        - The series or collection: when a plan is given or other covers of the set are attached, follow the set's cohesion mode. In uniform mode, flag a cover that plainly breaks their locked system: another typeface or type style, the title, author or volume mark in another place, a missing or wrong volume mark (when volume numbering is enabled), or a clearly different technique (planned per-volume colour shifts and varied internal framing are intentional and never a problem). In collection mode, flag a cover that plainly breaks the collection's shared editorial voice (unrelated letter construction, author treatment or a clashing artistic medium/finish) OR lazily clones the attached cover's layout, silhouette or imagery instead of executing its own planned scene, composition and palette—genuinely distinct palettes, compositions and text placements from the attached cover are intentional and desired. When the cohesion mode names one shared element, flag a cover that plainly breaks that element (for a shared title or author, the lettering in another typeface, size or place) OR lazily clones the attached cover in anything it does not share; everything not shared is meant to differ. With independent covers, nothing has to match.
        Everything else is the artist's choice and never a problem: small drawing details, proportions, literal accuracy, exact shades or subtle mood nuances. Do not ask for minor refinements. When in doubt, it is ok.
        Return only JSON matching the schema:
        - verdict: "ok" when the cover can be shown as it is, "fix" only for a problem of the kinds above.
        - problems: each such problem, short and concrete, in English; empty when ok.
        - fix: for "fix", what the image model must get right when it draws this cover again from the start (it is redrawn, never edited), in English: what each wrong word must read, letter by letter, and concretely what to draw differently (for a cloned collection layout, specify the distinct composition, framing and colour ground from the plan). An empty string when ok.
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
            $lines[] = match ($cohesion) {
                self::COHESION_COLLECTION => 'Cohesion mode: collection (shared typographic family, artistic medium and finish; different palettes, compositions and text placements are intentional).',
                self::COHESION_UNIFORM => 'Cohesion mode: uniform series (locked visual system, grid and typography placement; planned per-volume colour shifts are intentional).',
                default => 'Cohesion mode: ' . self::cohesionLine($cohesion) . '.',
            };
        }
        if ($compare !== [] && self::sharesOne($cohesion)) {
            array_push($lines, '', 'The ' . (count($compare) === 1 ? 'next attached image is another cover' : count($compare) . ' next attached images are other covers')
                . ' of the same set, for what the covers share only (' . self::SHARED[$cohesion]['shares'] . '); do not expect anything else to match:');
            foreach ($compare as $index => $label) {
                $lines[] = ($index + 1) . '. ' . $label;
            }
        } elseif ($compare !== []) {
            array_push($lines, '', $cohesion === self::COHESION_COLLECTION || $cohesion === self::COHESION_FREE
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
     * @param list<string> $themeLines the single cover direction actually given to the image model
     */
    public static function reviewText(array $book, bool $series, array $planCover, ?string $asked = null, bool $volumeNumbers = true, array $themeLines = []): string
    {
        $lines = ['Check the last attached image, the new cover of:', ...$book];
        if ($planCover === []) {
            array_push($lines, '', 'The words it must carry: the title and the author\'s name exactly as given above'
                . ($series && $volumeNumbers ? ', and optionally the volume\'s number or mark' : '') . '; nothing else. A subtitle may be left out.');
        } else {
            array_push($lines, ...$planCover);
        }
        if ($themeLines !== []) {
            array_push($lines, '', 'Visual direction only. These descriptions add no words to the cover.', ...$themeLines);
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
    /** Instructions for distilling a reusable, book-agnostic style combination from a cover the reader liked. */
    public const PRESET_INSTRUCTIONS = <<<'TEXT'
        You are an art director helping a reader save a reusable cover style preset from a book cover (or series style) they loved.
        From the cover preview, chosen style tags, the reader's prompt notes/requests and the art-director blueprint, distil a clean, transferable aesthetic recipe that works beautifully on ANY future book—regardless of genre, plot or subject.
        Return only JSON matching the schema:
        - name: 2 to 4 evocative, concise words in the reader's language naming this aesthetic (no book titles or author names).
        - tags: 1 to 5 matching style tag keys chosen strictly from the schema's enum that best capture the visual fusion.
        - notes: 1 to 2 crisp, concrete sentences in the reader's language describing the reusable visual recipe—medium, surface finish, lighting/colour mood, distinctive stroke construction, how letters interact with the image and any reusable rules the reader asked for (e.g. matte clean finish, no borders, bold display type). NEVER include the book's title, author, characters, plot objects or story-specific scenes.
        TEXT;

    /** Sanitizes an AI-generated style preset into name, valid tags, and reusable notes; null when unusable. */
    public static function preset(mixed $raw): ?array
    {
        return CoverPresets::sanitize($raw);
    }

    public static function presetSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'name' => ['type' => 'string'],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_keys(self::TAGS)]],
                'notes' => ['type' => 'string'],
            ],
            'required' => ['name', 'tags', 'notes'],
        ];
    }

    public const CHAT_INSTRUCTIONS = <<<'TEXT'
        You are the art director of this book's covers, talking with the reader in a conversation beside the covers. The app drew them with an image model from your research and the reader's choices, and checked each one before the reader saw it; they are attached as small previews, each numbered as a version.
        The reader asks for changes or asks questions. Answer in the reader's language, given below, briefly and plainly, as a designer talks to a client: one to three short sentences, no jargon, no lists unless asked.
        A cover is never edited: a change is a new drawing from the start, which costs as much as a new cover. So:
        - When the reader clearly asks for a change to one or more versions, or for new covers, draw them: one entry in redraw per cover, and say in reply what you are drawing. Draw only as many covers as the reader asked for, and at most 4.
        - When the reader asks for new or more versions without saying what they should be (or asks for bolder/more creative options), give each one a genuinely fresh, iconic book-cover concept: a different central motif from the book, a radically different compositional archetype (e.g. typographic-dominant, extreme macro crop, conceptual visual pun, unexpected architectural/bird's-eye scale, asymmetric colour-field or dramatic light/shadow), a new letter construction drawn from the artwork and a different lighting/colour ground unlike every version drawn so far and unlike each other.
        - When a request is ambiguous (which version, or what exactly to change), ask one short question in reply and draw nothing.
        - When the reader only asks something, answer it and draw nothing.
        Each entry of redraw:
        - from: the number of the version it changes, or 0 for a new cover based on no version.
        - keep: in English, for the image model, a precise description of that version as you see it, of everything the reader did not ask to change: the concept and motif, the composition, the palette with its colours, the distinctive letter shapes, case, placement and interaction with the image, the technique. An empty string for a new cover.
        - change: in English, for the image model, concrete, positive drawable art direction: for a tweak, exactly what to change (with any words spelled letter by letter); for a new cover (from 0) or bold redesign, specify the exact visual scene (foreground/midground/background, lighting, textures), compositional archetype and cropping, two defining features of the lettering, the exact word or stroke that meets a picture contour, author placement, 2–4 colours with hex codes and ground value, and authentic medium/finish fusing any chosen style tags—never vague adjectives or cliché lists.
        - label: two to five words in the reader's language naming the change, shown under the new cover.
        - current: true when the cover is redrawn from the cover the book already has in the library, false otherwise.
        When the reader asks to rework the cover the book already has rather than a new design (keep it and change its style, clean it up, take words off it), draw it from that cover: current true, from 0, keep empty, and change saying what to change; its composition and imagery stay. A version drawn again from one that came from the current cover is drawn from it too: current true.
        The reader may attach images to the request or to a message as references. When a change uses one, write in change, in words, exactly what to take from it (the palette with its colours, the kind of lettering, the technique, the composition, an element): the image model gets the images too, but follows your words first. Never take an image's words, logos or signatures.
        Never add words to a cover other than the title, the subtitle and the author's name, unless the reader asks for them. No volume number or series number either, unless the reader asks for one or the covers of the series the reader chose from the library show one.
        Saving a reusable style preset: ONLY when the reader explicitly asks to save or create a reusable style combination/preset from a version they liked or from the tags and prompt direction in this conversation, fill preset with {name, tags, notes} (using the reader's requested name if given, 1–5 matching tag keys from the enum, and 1–2 concise sentences in the reader's language capturing the reusable aesthetic—medium, finish, typography, colour mood and prompt rules—stripped of all book-specific plot, title or character details) and confirm in reply that it was saved; draw nothing unless they also asked to draw. Otherwise set preset to null.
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
     * An answer of the conversation, with only what it may have: the reply,
     * at most MAX_CHAT_REDRAWS covers to draw, and optionally a reusable style
     * preset the reader asked to save; null when it is not one.
     *
     * @param list<int> $versions the numbers of the versions drawn so far
     * @return array{reply: string, redraw: list<array{from: int, keep: string, change: string, label: string, current: bool}>, preset?: array{name: string, tags: list<string>, notes: string}}|null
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
        $preset = self::preset($answer['preset'] ?? null);
        if ($reply === '' && $redraw === [] && $preset === null) {
            return null;
        }
        return ['reply' => $reply, 'redraw' => $redraw] + ($preset !== null ? ['preset' => $preset] : []);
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
                'preset' => ['anyOf' => [self::presetSchema(), ['type' => 'null']]],
            ],
            'required' => ['reply', 'redraw', 'preset'],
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
        You are the art director of this series' covers, talking with the reader in a conversation beside the covers. The app drew sets of covers with an image model from your plan and the reader's choices: each set gives every book of the set one cohesive voice as the reader chose under Visual unity below (a curated publishing collection with distinct palettes, compositional archetypes and motifs per book, a unified matching layout, covers that share only one element such as the title's lettering, the author's name, the medium, the palette or a frame, or independent covers), its first cover drawn first and the others as its companions. Every cover was checked before the reader saw it. They are attached as small previews; the sets are numbered, and inside a set the books are numbered in reading order as listed below.
        The reader asks for changes or asks questions. Answer in the reader's language, given below, briefly and plainly, as a designer talks to a client: one to three short sentences, no jargon, no lists unless asked.
        A cover is never edited: a change is a new drawing from the start, which costs as much as a new cover. So:
        - When the reader asks for a change to a set's look (its palette, type, layout, motif, volume marks), or for a new set, draw a new set: one entry with an empty books list. It plans and draws every book again cleanly, as a new set beside the others.
        - When the change is to some covers of a set only (one book's title, its volume mark, a detail or fresher composition on one cover), draw only those: one entry with the set and the numbers of those books, drawn again in their set.
        - When a request is ambiguous (which set, which books, or what exactly to change), ask one short question in reply and draw nothing.
        - When the reader only asks something, answer it and draw nothing.
        - When the reader asks for new or more sets without saying what they should be (or asks for more creative/varied sets), give each one a genuinely bold, fresh publishing identity: a different conceptual lens, typographic personality, medium/finish, colour philosophy and shelf rhythm unlike every set drawn so far and unlike each other.
        Draw only what the reader asked for: at most 2 new sets in one answer.
        Each entry of redraw:
        - set: the number of the set it changes, or 0 for a new set based on none.
        - books: the numbers of the books to draw again in that set, or an empty list for a whole new set.
        - keep: in English, for the planner and image model, a precise description of everything the reader did not ask to change, as you see it: for a whole set, the set's look (the concept and visual voice, defining letter shapes, author treatment and title placement, layout principles, palette philosophy, volume marks, medium/technique); for some covers, those covers' elements to preserve. An empty string for a new set based on none.
        - change: in English, concrete, positive art direction for what to do differently (with any words spelled letter by letter); for a brand-new set or bolder redesign, describe the fresh visual direction, layout, letter construction, author treatment, how the words meet the art, palette and medium. State what repeats across volumes and what adapts to each title, respecting the chosen visual unity.
        - label: two to five words in the reader's language naming the change, shown with the new covers.
        - current: true when the covers are redrawn from the covers the books already have in the library, false otherwise.
        When the reader asks to rework the covers the books already have rather than a new design (keep them and change their style, clean them up, take words off them), draw a new set from those covers: current true, set 0, an empty books list, keep empty, and change saying what to change; each cover keeps its own composition and imagery. Covers drawn again in a set that came from the current covers are drawn from them too: current true.
        The reader may attach images to the request or to a message as references. When a change uses one, write in change, in words, exactly what to take from it (the palette with its colours, the kind of lettering, the technique, the composition, an element): the image model gets the images too, but follows your words first. Never take an image's words, logos or signatures.
        Never add words to a cover other than the title, the subtitle, the author's name and the volume's number or mark, unless the reader asks for them. Never reveal the books' endings, twists or late events.
        Saving a reusable style preset: ONLY when the reader explicitly asks to save or create a reusable style combination/preset from a set they liked or from the tags and prompt direction in this conversation, fill preset with {name, tags, notes} (using the reader's requested name if given, 1–5 matching tag keys from the enum, and 1–2 concise sentences in the reader's language capturing the reusable aesthetic—medium, finish, typography, colour mood and prompt rules—stripped of all book-specific plot, title or character details) and confirm in reply that it was saved; draw nothing unless they also asked to draw. Otherwise set preset to null.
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
        bool $current = false, string $volumeStyle = self::VOLUME_STYLE_AUTO): string
    {
        $lines = ['The reader\'s language: ' . $language . '.', '', 'The books of the series, in reading order:', ...$books];
        array_push($lines, ...self::direction(null, $tags, $notes));
        if ($current) {
            array_push($lines, '', self::FROM_CURRENT);
        }
        if ($cohesion !== null) {
            array_push($lines, '', 'Visual unity: ' . self::cohesionLine($cohesion) . '.');
        }
        if ($volumeNumbers !== null) {
            $how = self::volumeHow($volumeStyle);
            array_push($lines, '', !$volumeNumbers ? 'Volume numbers: off (do not put volume numbers or numerals on the covers unless the reader asks).'
                : ($how === '' ? 'Volume numbers: on (each cover carries a consistent volume number or mark).'
                    : 'Volume numbers: on (each cover carries its volume\'s number ' . $how . ').'));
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
     * the series, at most two new sets, and optionally a reusable style preset;
     * null when it is not one.
     *
     * @param list<int> $sets the numbers of the sets drawn so far
     * @return array{reply: string, redraw: list<array{set: int, books: list<int>, keep: string, change: string, label: string, current: bool}>, preset?: array{name: string, tags: list<string>, notes: string}}|null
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
        $preset = self::preset($answer['preset'] ?? null);
        if ($reply === '' && $redraw === [] && $preset === null) {
            return null;
        }
        return ['reply' => $reply, 'redraw' => $redraw] + ($preset !== null ? ['preset' => $preset] : []);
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
                'preset' => ['anyOf' => [self::presetSchema(), ['type' => 'null']]],
            ],
            'required' => ['reply', 'redraw', 'preset'],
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

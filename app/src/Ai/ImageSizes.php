<?php

declare(strict_types=1);

namespace Foliore\Ai;

/**
 * The sizes the Images API draws, for improving a cover (Atelier's editSize
 * and upscaleSizes). GPT Image 2 and later draw any size in multiples of 16
 * up to 3840 pixels on the longer side and 8.3 megapixels, at up to 3:1; the
 * models before it draw only 1024 × 1024, 1024 × 1536 and 1536 × 1024.
 */
final class ImageSizes
{
    /** The resolutions offered: the cover's own (or the standard one, when it is smaller), half as large again, and twice as large. */
    public const SCALES = ['1', '1.5', '2'];
    public const MAX_SIDE = 3840;
    public const MAX_PIXELS = 8_294_400;
    public const MIN_PIXELS = 655_360;
    private const MAX_RATIO = 3.0;
    /** The full size the API draws a portrait in (1024 × 1536): a smaller cover comes out at least this large. */
    public const STANDARD_PIXELS = 1024 * 1536;
    private const FIXED = [[1024, 1024], [1024, 1536], [1536, 1024]];

    /**
     * What each scale makes of a cover of this size. The first is always
     * there, and says whether it keeps the cover's size ("same"), brings it
     * up or the model's own ("standard") or down to the API's largest
     * ("largest"). The others are left out with why: the model draws only
     * its fixed sizes ("model"), or the API can't draw them ("limit").
     *
     * @return list<array{scale: string, width: ?int, height: ?int, kind: ?string, unavailable: ?string}>
     */
    public static function enhance(int $width, int $height, bool $flexible): array
    {
        $ratio = $width > 0 && $height > 0 ? $width / $height : 2 / 3;
        $pixels = max(1, $width * $height);
        if (!$flexible || $ratio > self::MAX_RATIO || $ratio < 1 / self::MAX_RATIO) {
            [$fixedWidth, $fixedHeight] = self::fixed($ratio);
            $options = [self::option('1', $fixedWidth, $fixedHeight, self::kind($pixels, $fixedWidth * $fixedHeight, 'standard'))];
            foreach (array_slice(self::SCALES, 1) as $scale) {
                $options[] = ['scale' => $scale, 'width' => null, 'height' => null, 'kind' => null, 'unavailable' => $flexible ? 'limit' : 'model'];
            }
            return $options;
        }
        $base = max($pixels, self::STANDARD_PIXELS);
        $largest = min(self::MAX_PIXELS, self::MAX_SIDE ** 2 * min($ratio, 1 / $ratio));
        $options = [];
        foreach (self::SCALES as $scale) {
            $wanted = $base * ((float) $scale) ** 2;
            if ($scale === '1') {
                [$fitWidth, $fitHeight] = self::fit($ratio, min($wanted, $largest));
                $kind = $wanted > $largest ? 'largest' : self::kind($pixels, $fitWidth * $fitHeight, 'standard');
                $options[] = self::option($scale, $fitWidth, $fitHeight, $kind);
            } elseif ($wanted > $largest) {
                $options[] = ['scale' => $scale, 'width' => null, 'height' => null, 'kind' => null, 'unavailable' => 'limit'];
            } else {
                [$fitWidth, $fitHeight] = self::fit($ratio, $wanted);
                $options[] = self::option($scale, $fitWidth, $fitHeight, null);
            }
        }
        return $options;
    }

    /** The resolution asked for (SCALES), or the cover's own. */
    public static function scale(mixed $value): string
    {
        return is_string($value) && in_array($value, self::SCALES, true) ? $value : self::SCALES[0];
    }

    /**
     * Whether a cover kept as it is (only made better) keeps its own
     * proportions with these chosen (width over height): when they are
     * within a tenth of its own, as 5:8 and 2:3 are, the person did not ask
     * for other ones.
     */
    public static function keepsProportions(int $width, int $height, float $ratio): bool
    {
        return $width > 0 && $height > 0 && $ratio > 0 && abs(($width / $height) / $ratio - 1) <= 0.1;
    }

    /**
     * What each scale makes of a cover of this size redrawn in other
     * proportions (width over height; null for its own): about as many
     * pixels as it has, or the standard size when it is smaller, as enhance()
     * answers for its own.
     *
     * @return list<array{scale: string, width: ?int, height: ?int, kind: ?string, unavailable: ?string}>
     */
    public static function redraw(int $width, int $height, ?float $ratio, bool $flexible): array
    {
        if ($ratio === null || $ratio <= 0 || $width <= 0 || $height <= 0) {
            return self::enhance($width, $height, $flexible);
        }
        $pixels = $width * $height;
        return self::enhance((int) round(sqrt($pixels * $ratio)), (int) round(sqrt($pixels / $ratio)), $flexible);
    }

    /**
     * The size a new cover is drawn at in these proportions (CoverDesign::RATIOS):
     * about as many pixels as the standard portrait, which is 2:3 itself. The
     * models before GPT Image 2 draw only their fixed sizes, so the others
     * fall back to 2:3. Answers the proportions drawn too.
     *
     * @return array{0: int, 1: int, 2: string}
     */
    public static function cover(string $ratio, bool $flexible): array
    {
        [$width, $height] = CoverDesign::RATIOS[$ratio] ?? CoverDesign::RATIOS[CoverDesign::DEFAULT_RATIO];
        if (!isset(CoverDesign::RATIOS[$ratio]) || (!$flexible && !in_array($ratio, CoverDesign::FIXED_RATIOS, true))) {
            $ratio = CoverDesign::DEFAULT_RATIO;
            [$width, $height] = CoverDesign::RATIOS[$ratio];
        }
        [$drawWidth, $drawHeight] = $flexible ? self::fit($width / $height, self::STANDARD_PIXELS) : self::fixed($width / $height);
        return [$drawWidth, $drawHeight, $ratio];
    }

    /** The size a scale makes, or the largest one available below it when it can't be had. @return array{0: int, 1: int} */
    public static function chosen(array $options, string $scale): array
    {
        $size = null;
        foreach ($options as $option) {
            if ($option['unavailable'] === null && (float) $option['scale'] <= (float) $scale) {
                $size = [$option['width'], $option['height']];
            }
        }
        return $size ?? [1024, 1536];
    }

    /** Same size as the cover, within a twentieth, or what it was made instead. */
    private static function kind(int $pixels, int $made, string $otherwise): string
    {
        return abs($made / $pixels - 1) <= 0.05 ? 'same' : $otherwise;
    }

    /** @return array{scale: string, width: int, height: int, kind: ?string, unavailable: null} */
    private static function option(string $scale, int $width, int $height, ?string $kind): array
    {
        return ['scale' => $scale, 'width' => $width, 'height' => $height, 'kind' => $kind, 'unavailable' => null];
    }

    /** The fixed size closest to the proportions. @return array{0: int, 1: int} */
    private static function fixed(float $ratio): array
    {
        $best = self::FIXED[0];
        foreach (self::FIXED as $size) {
            if (abs(log($size[0] / $size[1] / $ratio)) < abs(log($best[0] / $best[1] / $ratio))) {
                $best = $size;
            }
        }
        return $best;
    }

    /**
     * The size in multiples of 16 closest to the proportions with about this
     * many pixels, within the API's limits ($pixels is at most the largest
     * the proportions allow, so rounding both sides down always fits).
     *
     * @return array{0: int, 1: int}
     */
    private static function fit(float $ratio, float $pixels): array
    {
        $width = sqrt($pixels * $ratio) / 16;
        $height = sqrt($pixels / $ratio) / 16;
        $best = [(int) floor($width) * 16, (int) floor($height) * 16];
        foreach ([[floor($width), ceil($height)], [ceil($width), floor($height)], [ceil($width), ceil($height)]] as [$w, $h]) {
            $size = [(int) $w * 16, (int) $h * 16];
            if (!self::valid($size[0], $size[1])) {
                continue;
            }
            $error = abs(log($size[0] / $size[1] / $ratio));
            $bestError = abs(log($best[0] / $best[1] / $ratio));
            if ($error < $bestError - 1e-9 || (abs($error - $bestError) <= 1e-9 && abs($size[0] * $size[1] - $pixels) < abs($best[0] * $best[1] - $pixels))) {
                $best = $size;
            }
        }
        return $best;
    }

    private static function valid(int $width, int $height): bool
    {
        return $width > 0 && $height > 0 && max($width, $height) <= self::MAX_SIDE && $width * $height <= self::MAX_PIXELS
            && $width * $height >= self::MIN_PIXELS && max($width, $height) / min($width, $height) <= self::MAX_RATIO;
    }
}

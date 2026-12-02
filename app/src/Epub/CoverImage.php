<?php

declare(strict_types=1);

namespace Foliore\Epub;

/**
 * Turns a cover image into the two JPEGs the library keeps: the cover, at most
 * 2560×3840 at quality 90 (the largest the AI draws an improved cover at:
 * ImageSizes), and a thumbnail for the grid, at most 420×630 at quality 84. Needs PHP's gd extension; without it, or for a
 * format gd cannot read (such as SVG), the book is imported without a cover
 * and shows up under Review.
 */
final class CoverImage
{
    public const COVER_WIDTH = 2560;
    public const COVER_HEIGHT = 3840;
    public const THUMB_WIDTH = 420;
    public const THUMB_HEIGHT = 630;

    /** @return array{cover: string, thumb: string, width: int, height: int}|null */
    public static function render(string $bytes): ?array
    {
        $image = self::decode($bytes);
        if ($image === null) {
            return null;
        }
        try {
            $width = imagesx($image);
            $height = imagesy($image);
            return [
                'cover' => self::scaledJpeg($image, $width, $height, self::COVER_WIDTH, self::COVER_HEIGHT, 90),
                'thumb' => self::scaledJpeg($image, $width, $height, self::THUMB_WIDTH, self::THUMB_HEIGHT, 84),
                'width' => $width,
                'height' => $height,
            ];
        } finally {
            imagedestroy($image);
        }
    }

    /**
     * The image as a JPEG within this size, or as it is when it is a JPEG
     * that fits already: a cover sent to the AI as a reference. Null when gd
     * can't read it.
     */
    public static function fitted(string $bytes, int $maxWidth, int $maxHeight): ?string
    {
        $size = @getimagesizefromstring($bytes);
        if ($size !== false && $size[2] === IMAGETYPE_JPEG && $size[0] <= $maxWidth && $size[1] <= $maxHeight) {
            return $bytes;
        }
        $image = self::decode($bytes);
        if ($image === null) {
            return null;
        }
        try {
            return self::scaledJpeg($image, imagesx($image), imagesy($image), $maxWidth, $maxHeight, 88);
        } finally {
            imagedestroy($image);
        }
    }

    /**
     * The picture gd reads from these bytes, or null: nothing gd cannot read
     * (SVG, HEIF), nothing larger than a cover may be, and nothing the host's
     * memory cannot hold. The caller destroys the image.
     */
    public static function decode(string $bytes): ?\GdImage
    {
        if ($bytes === '' || strlen($bytes) > EpubArchive::ENTRY_BYTES || !function_exists('imagecreatefromstring')) {
            return null;
        }
        $format = self::detectedFormat($bytes);
        if (in_array($format, ['svg', 'unknown', 'heif'], true) || ($format === 'avif' && !function_exists('imagecreatefromavif'))) {
            return null;
        }
        $size = @getimagesizefromstring($bytes);
        if ($size === false || $size[0] <= 0 || $size[1] <= 0) {
            return null;
        }
        [$width, $height] = $size;
        if ($width * $height > EpubArchive::IMAGE_PIXELS || !self::ensureMemory($width * $height * 5 + 16 * 1024 * 1024)) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        return $image === false ? null : $image;
    }

    public static function detectedFormat(string $bytes): string
    {
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'jpeg';
        }
        if (str_starts_with($bytes, "\x89PNG")) {
            return 'png';
        }
        if (str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a')) {
            return 'gif';
        }
        if (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return 'webp';
        }
        if (str_starts_with($bytes, 'BM')) {
            return 'bmp';
        }
        if (substr($bytes, 4, 4) === 'ftyp') {
            $brand = substr($bytes, 8, 4);
            if (str_starts_with($brand, 'avi')) {
                return 'avif';
            }
            if (str_starts_with($brand, 'hei') || in_array($brand, ['mif1', 'msf1'], true)) {
                return 'heif';
            }
        }
        $prefix = strtolower(ltrim(preg_replace('/^\xEF\xBB\xBF/', '', substr($bytes, 0, 4096)) ?? ''));
        if (str_starts_with($prefix, '<svg') || (str_starts_with($prefix, '<?xml') && str_contains($prefix, '<svg'))) {
            return 'svg';
        }
        return 'unknown';
    }

    private static function scaledJpeg(\GdImage $image, int $width, int $height, int $maxWidth, int $maxHeight, int $quality): string
    {
        $scale = min(1.0, $maxWidth / $width, $maxHeight / $height);
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));
        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        // JPEG has no transparency: transparent areas become white, like a printed page.
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagealphablending($canvas, true);
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
        ob_start();
        imagejpeg($canvas, null, $quality);
        $jpeg = (string) ob_get_clean();
        imagedestroy($canvas);
        return $jpeg;
    }

    /** Raises PHP's memory limit for a large image when the host allows it. */
    private static function ensureMemory(int $needed): bool
    {
        $limit = self::bytes((string) ini_get('memory_limit'));
        if ($limit < 0) {
            return true;
        }
        $available = $limit - memory_get_usage(true);
        if ($available >= $needed) {
            return true;
        }
        $wanted = memory_get_usage(true) + $needed + 32 * 1024 * 1024;
        if ($wanted > 1024 * 1024 * 1024) {
            return false;
        }
        return @ini_set('memory_limit', (string) $wanted) !== false && self::bytes((string) ini_get('memory_limit')) >= $wanted;
    }

    private static function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $number = (int) $value;
        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    }
}

<?php

declare(strict_types=1);

namespace Foliore\Sync;

/** A JSON number kept as written, the way kotlinx keeps a JsonLiteral's content. */
final class JsonNumber
{
    public function __construct(public readonly string $literal)
    {
    }

    /** Kotlin's Double.toString(): 1.0, 2.5, 1.0E7, 1.0E-4. */
    public static function double(float $value): self
    {
        if (is_nan($value) || is_infinite($value)) {
            throw new \InvalidArgumentException('JSON has no NaN or infinity');
        }
        $abs = abs($value);
        if ($value == 0.0 || ($abs >= 1e-3 && $abs < 1e7)) {
            $text = var_export($value, true); // shortest form that reads back the same
            if (!str_contains($text, '.') && !str_contains($text, 'E') && !str_contains($text, 'e')) {
                $text .= '.0';
            }
            return new self($text);
        }
        $exponent = (int) floor(log10($abs));
        $mantissa = $value / (10 ** $exponent);
        if (abs($mantissa) >= 10) {
            $mantissa /= 10;
            $exponent++;
        }
        $digits = var_export($mantissa, true);
        if (!str_contains($digits, '.')) {
            $digits .= '.0';
        }
        return new self($digits . 'E' . $exponent);
    }

    public function toFloat(): float
    {
        return (float) $this->literal;
    }
}

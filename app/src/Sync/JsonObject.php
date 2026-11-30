<?php

declare(strict_types=1);

namespace Foliore\Sync;

/** A JSON object that keeps its key order, like kotlinx's JsonObject. */
final class JsonObject
{
    /** @param array<string, mixed> $fields */
    public function __construct(public array $fields = [])
    {
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->fields);
    }

    public function get(string $key): mixed
    {
        return $this->fields[$key] ?? null;
    }

    public function set(string $key, mixed $value): self
    {
        $this->fields[$key] = $value;
        return $this;
    }

    /** A copy with these keys replaced in place or appended, like Kotlin's map + map. @param array<string, mixed> $values */
    public function with(array $values): self
    {
        $copy = clone $this;
        foreach ($values as $key => $value) {
            $copy->fields[(string) $key] = $value;
        }
        return $copy;
    }

    public function without(string $key): self
    {
        $copy = clone $this;
        unset($copy->fields[$key]);
        return $copy;
    }

    public function string(string $key): ?string
    {
        $value = $this->fields[$key] ?? null;
        if ($value instanceof JsonNumber) {
            return $value->literal;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        return is_string($value) ? $value : null;
    }

    public function int(string $key): ?int
    {
        $value = $this->fields[$key] ?? null;
        if ($value instanceof JsonNumber && preg_match('/^-?\d+$/', $value->literal) === 1) {
            return (int) $value->literal;
        }
        return null;
    }

    /** jsonPrimitive.booleanOrNull == true: the literal true, or the text "true". */
    public function isTrue(string $key): bool
    {
        $value = $this->fields[$key] ?? null;
        return $value === true || $value === 'true';
    }

    public function object(string $key): ?self
    {
        $value = $this->fields[$key] ?? null;
        return $value instanceof self ? $value : null;
    }

    /** @return list<mixed> */
    public function list(string $key): array
    {
        $value = $this->fields[$key] ?? null;
        return is_array($value) ? $value : [];
    }

    /** @return list<self> objects of a list field, skipping anything else */
    public function objects(string $key): array
    {
        return array_values(array_filter($this->list($key), static fn ($item): bool => $item instanceof self));
    }

    public function __toString(): string
    {
        return Json::encode($this);
    }

    public function __clone()
    {
        // Values are treated as immutable; a shallow copy is enough.
    }
}

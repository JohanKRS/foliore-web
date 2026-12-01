<?php

declare(strict_types=1);

namespace Foliore\Ai;

use Foliore\Storage\Settings;
use Foliore\Json\Json;
use Foliore\Json\JsonNumber;
use Foliore\Json\JsonObject;

/**
 * The prompts of AI covers someone chose (AiCoverPromptRepository in the
 * app), so a new cover for the next book of a series follows the look of the
 * previous one.
 */
final class CoverPrompts
{
    private const KEY = 'ai.coverPrompts';

    public function __construct(private readonly Settings $settings)
    {
    }

    /** @return list<JsonObject> */
    public function all(): array
    {
        $text = $this->settings->get(self::KEY);
        if ($text === null) {
            return [];
        }
        try {
            $records = Json::decode($text);
        } catch (\JsonException) {
            return [];
        }
        return self::latest(is_array($records) ? $records : []);
    }

    /** @param list<JsonObject> $records */
    private function replaceAll(array $records): void
    {
        $this->settings->set(self::KEY, Json::encode(self::latest($records)));
    }

    /**
     * The record of a cover chosen here (AiCoverPromptRecord): fields the app
     * reads without a default are always written, null when unknown.
     *
     * @param array{bookId: string, prompt: string, style: string, reference: ?array} $chosen
     */
    public function add(array $chosen, string $title, ?string $seriesName, ?float $seriesIndex, int $nowMillis): JsonObject
    {
        $reference = $chosen['reference'];
        $record = new JsonObject([
            'id' => $chosen['bookId'] . '-' . $nowMillis,
            'bookId' => $chosen['bookId'],
            'title' => $title,
            'seriesName' => $seriesName,
            'seriesIndex' => $seriesIndex === null ? null : JsonNumber::double($seriesIndex),
            'coverImagePath' => null,
            'prompt' => $chosen['prompt'],
            'style' => $chosen['style'],
            'selectedAtEpochMillis' => new JsonNumber((string) $nowMillis),
            'referenceBookId' => $reference['bookId'] ?? null,
            'referencePrompt' => $reference['prompt'] ?? null,
            'referenceCoverImagePath' => null,
        ]);
        $this->replaceAll([...$this->all(), $record]);
        return $record;
    }

    /**
     * coverPromptReferenceFor in the app: the latest cover chosen for another
     * book of the same series, or else the latest one chosen for this book.
     *
     * @return array{bookId: string, title: string, style: string, prompt: string}|null
     */
    public function referenceFor(string $bookId, ?string $seriesName): ?array
    {
        $latestFirst = array_reverse($this->all());
        $series = $seriesName === null ? '' : trim($seriesName);
        $pick = null;
        if ($series !== '') {
            foreach ($latestFirst as $record) {
                $name = $record->get('seriesName');
                if ($record->get('bookId') !== $bookId && is_string($name) && mb_strtolower($name) === mb_strtolower($series)) {
                    $pick = $record;
                    break;
                }
            }
        }
        if ($pick === null) {
            foreach ($latestFirst as $record) {
                if ($record->get('bookId') === $bookId) {
                    $pick = $record;
                    break;
                }
            }
        }
        if ($pick === null || !is_string($pick->get('prompt')) || !is_string($pick->get('title'))) {
            return null;
        }
        return [
            'bookId' => (string) $pick->get('bookId'),
            'title' => $pick->get('title'),
            'style' => is_string($pick->get('style')) ? $pick->get('style') : '',
            'prompt' => $pick->get('prompt'),
        ];
    }

    /**
     * The latest record per id, oldest first, at most 250
     * (AiCoverPromptRepository); records that do not look like one are left out.
     *
     * @param list<mixed> $records
     * @return list<JsonObject>
     */
    private static function latest(array $records): array
    {
        $latest = [];
        foreach ($records as $record) {
            if (!$record instanceof JsonObject || !is_string($record->get('id')) || self::millis($record) === null) {
                continue;
            }
            $id = $record->get('id');
            if (!isset($latest[$id]) || self::millis($latest[$id]) < self::millis($record)) {
                $latest[$id] = $record;
            }
        }
        $records = array_values($latest);
        usort($records, static fn (JsonObject $a, JsonObject $b): int => (self::millis($a) <=> self::millis($b))
            ?: Json::compareText((string) $a->get('id'), (string) $b->get('id')));
        return array_slice($records, -250);
    }

    /** selectedAtEpochMillis, an integer literal as kotlinx requires; null when it is not one. */
    private static function millis(JsonObject $record): ?int
    {
        $value = $record->get('selectedAtEpochMillis');
        if (!$value instanceof JsonNumber || preg_match('/^-?\d{1,19}$/D', $value->literal) !== 1) {
            return null;
        }
        $number = filter_var($value->literal, FILTER_VALIDATE_INT);
        return $number === false ? null : $number;
    }
}

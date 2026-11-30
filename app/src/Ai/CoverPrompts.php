<?php

declare(strict_types=1);

namespace Foliore\Ai;

use Foliore\Storage\Settings;
use Foliore\Sync\Json;
use Foliore\Sync\JsonNumber;
use Foliore\Sync\JsonObject;
use Foliore\Sync\Manifest;

/**
 * The prompts of AI covers someone chose (AiCoverPromptRepository in the
 * app). They travel in the library index as aiCoverPrompts, so a new cover
 * for the next book of a series follows the look of the previous one, on
 * whichever device it was made.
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
        return Manifest::aiCoverPrompts(is_array($records) ? $records : []);
    }

    /** @param list<JsonObject> $records */
    public function replaceAll(array $records): void
    {
        $this->settings->set(self::KEY, Json::encode(Manifest::aiCoverPrompts($records)));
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
}

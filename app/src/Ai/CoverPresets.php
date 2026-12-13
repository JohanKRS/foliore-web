<?php

declare(strict_types=1);

namespace Foliore\Ai;

use Foliore\Http\HttpError;
use Foliore\Storage\Settings;

/**
 * Editable cover style combinations saved per account in Settings.
 * Each combination keeps a short name, a set of CoverDesign::TAGS keys,
 * and an optional reusable style note (aesthetic direction stripped of
 * book-specific details). Built-in starter mixes can be customised or hidden
 * and restored at any time.
 */
final class CoverPresets
{
    private const SETTINGS_KEY = 'ai.coverPresets';
    public const MAX_PRESETS = 24;
    public const MAX_NAME = 60;
    public const MAX_NOTES = 500;
    /** Built-in starter combo keys shown unless hidden or replaced by the user. */
    public const BUILTINS = ['hybrid', 'acidPress', 'orbitalFlight', 'cutSignal', 'carvedSaga', 'skyGeometry', 'strata', 'electricScript', 'softRelief',
        'paperTheatre', 'midnightJazz', 'hiddenFigure', 'stoneArchive', 'wildSilk', 'splitCity', 'chromeDream', 'ribbonDance',
        'cordelPrint', 'velvetNight', 'concreteDream', 'secretFile', 'flowerStitch', 'rockGig', 'tornGlass', 'wordPicture',
        'collector', 'swiss', 'noir', 'surrealPop', 'literary', 'darkAcademia', 'gothicEngraving', 'fairyTale', 'epicFantasy',
        'pulpSciFi', 'celestialMap', 'goldenDeco', 'tarotCard', 'ukiyo', 'botanicalPlate', 'photoThriller', 'bauhausPoster', 'punkZine', 'oldMaster', 'softWatercolour'];

    public function __construct(private readonly Settings $settings)
    {
    }

    /**
     * All custom combinations and any hidden built-in starter keys.
     *
     * @return array{items: list<array{id: string, name: string, tags: list<string>, notes: string}>, hidden: list<string>}
     */
    public function all(): array
    {
        $raw = $this->settings->get(self::SETTINGS_KEY);
        if (!is_string($raw) || $raw === '') {
            return ['items' => [], 'hidden' => []];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return ['items' => [], 'hidden' => []];
        }
        $items = [];
        $seen = [];
        foreach (is_array($decoded['items'] ?? null) ? $decoded['items'] : [] as $entry) {
            if (!is_array($entry) || count($items) >= self::MAX_PRESETS) {
                continue;
            }
            $id = is_string($entry['id'] ?? null) ? trim($entry['id']) : '';
            $clean = self::sanitize($entry);
            if ($id === '' || $clean === null || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $items[] = ['id' => $id] + $clean;
        }
        $hidden = [];
        foreach (is_array($decoded['hidden'] ?? null) ? $decoded['hidden'] : [] as $key) {
            if (is_string($key) && in_array($key, self::BUILTINS, true) && !in_array($key, $hidden, true)) {
                $hidden[] = $key;
            }
        }
        return ['items' => $items, 'hidden' => $hidden];
    }

    /**
     * Creates or updates a saved combination. Updating by matching id replaces
     * that entry; creating without id updates an existing entry with the same
     * name (case-insensitive) so repeated agent saves refine rather than duplicate.
     *
     * @return array{preset: array{id: string, name: string, tags: list<string>, notes: string}, presets: array{items: list<array{id: string, name: string, tags: list<string>, notes: string}>, hidden: list<string>}}
     */
    public function save(array $data): array
    {
        $clean = self::sanitize($data);
        if ($clean === null) {
            throw new HttpError(400, 'invalid_field', 'A style combination needs a name and at least one tag or style note.', ['field' => 'name']);
        }
        $state = $this->all();
        $replaces = is_string($data['replacesBuiltin'] ?? null) ? trim($data['replacesBuiltin']) : '';
        if ($replaces !== '' && in_array($replaces, self::BUILTINS, true) && !in_array($replaces, $state['hidden'], true)) {
            $state['hidden'][] = $replaces;
        }
        $id = is_string($data['id'] ?? null) ? trim($data['id']) : '';
        $matchIndex = null;
        if ($id !== '') {
            foreach ($state['items'] as $index => $item) {
                if ($item['id'] === $id) {
                    $matchIndex = $index;
                    break;
                }
            }
        }
        if ($id === '' && ($data['createOnly'] ?? false) === true) {
            // A generated name may coincide with an existing personal combination.
            $taken = array_map('mb_strtolower', array_column($state['items'], 'name'));
            $base = $clean['name'];
            for ($n = 2; in_array(mb_strtolower($clean['name']), $taken, true); $n++) {
                $suffix = ' (' . $n . ')';
                $clean['name'] = rtrim(mb_substr($base, 0, self::MAX_NAME - mb_strlen($suffix))) . $suffix;
            }
        } elseif ($matchIndex === null) {
            $folded = mb_strtolower($clean['name']);
            foreach ($state['items'] as $index => $item) {
                if (mb_strtolower($item['name']) === $folded) {
                    $matchIndex = $index;
                    break;
                }
            }
        }
        if ($matchIndex !== null) {
            $saved = ['id' => $state['items'][$matchIndex]['id']] + $clean;
            $state['items'][$matchIndex] = $saved;
        } else {
            if (count($state['items']) >= self::MAX_PRESETS) {
                throw new HttpError(400, 'invalid_field', 'At most ' . self::MAX_PRESETS . ' saved style combinations are allowed.', ['field' => 'presets']);
            }
            $saved = ['id' => 'p_' . bin2hex(random_bytes(6))] + $clean;
            array_unshift($state['items'], $saved);
        }
        $this->persist($state);
        return ['preset' => $saved, 'presets' => $state];
    }

    /**
     * Deletes a custom combination by id, or hides a built-in starter ("builtin:<key>").
     *
     * @return array{presets: array{items: list<array{id: string, name: string, tags: list<string>, notes: string}>, hidden: list<string>}}
     */
    public function delete(string $id): array
    {
        $id = trim($id);
        $state = $this->all();
        if (str_starts_with($id, 'builtin:')) {
            $key = substr($id, strlen('builtin:'));
            if (!in_array($key, self::BUILTINS, true)) {
                throw new HttpError(404, 'not_found', 'Unknown starter combination.');
            }
            if (!in_array($key, $state['hidden'], true)) {
                $state['hidden'][] = $key;
                $this->persist($state);
            }
            return ['presets' => $state];
        }
        $before = count($state['items']);
        $state['items'] = array_values(array_filter($state['items'], static fn (array $item): bool => $item['id'] !== $id));
        if (count($state['items']) === $before) {
            throw new HttpError(404, 'not_found', 'Style combination not found.');
        }
        $this->persist($state);
        return ['presets' => $state];
    }

    /**
     * Restores all hidden built-in starter combinations.
     *
     * @return array{presets: array{items: list<array{id: string, name: string, tags: list<string>, notes: string}>, hidden: list<string>}}
     */
    public function restoreDefaults(): array
    {
        $state = $this->all();
        if ($state['hidden'] !== []) {
            $state['hidden'] = [];
            $this->persist($state);
        }
        return ['presets' => $state];
    }

    /**
     * Keeps only valid CoverDesign::TAGS keys, preserving order without duplicates.
     *
     * @return list<string>
     */
    public static function tagKeys(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $keys = [];
        foreach ($raw as $key) {
            if (is_string($key) && array_key_exists($key, CoverDesign::TAGS) && !in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }
        return $keys;
    }

    /**
     * Validates and normalises a style combination payload.
     *
     * @return array{name: string, tags: list<string>, notes: string}|null
     */
    public static function sanitize(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $name = is_string($raw['name'] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', $raw['name'])) : '';
        $name = trim(mb_substr($name, 0, self::MAX_NAME));
        $tags = self::tagKeys($raw['tags'] ?? []);
        $notes = is_string($raw['notes'] ?? null) ? trim(mb_substr(trim($raw['notes']), 0, self::MAX_NOTES)) : '';
        if ($name === '' || ($tags === [] && $notes === '')) {
            return null;
        }
        return ['name' => $name, 'tags' => $tags, 'notes' => $notes];
    }

    private function persist(array $state): void
    {
        $this->settings->set(self::SETTINGS_KEY, json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}

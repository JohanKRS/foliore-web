<?php

declare(strict_types=1);

namespace Foliore\Dictionary;

use Foliore\Storage\Settings;
use Foliore\Update\GitHub;
use Foliore\Update\Releases;
use Foliore\Update\UpdateError;

/**
 * The dictionaries that can be added: catalog.json on this repository's
 * "dictionaries" release, which tools/dictionaries/mirror.py makes from
 * Wiktionary's StarDict dictionaries (xxyzz/wiktionary_stardict). The list
 * is kept in the main database's settings and asked again after a day.
 */
final class Catalog
{
    public const TAG = 'dictionaries';
    private const KEY = 'dictionaries.catalog';
    private const CHECKED_KEY = 'dictionaries.catalogCheckedAt';
    private const DAY = 86400;
    private const MAX_BYTES = 2 * 1024 * 1024;
    /** No dictionary of the catalog comes near this, unpacked. */
    public const MAX_DICTIONARY = 1024 * 1024 * 1024;
    public const ID = '/^[a-z]{2,3}(?:-[a-z]{2,3}){0,3}$/';

    public function __construct(private readonly Settings $settings, private readonly GitHub $github)
    {
    }

    public static function url(string $file): string
    {
        return 'https://github.com/' . Releases::REPOSITORY . '/releases/download/' . self::TAG . '/' . rawurlencode($file);
    }

    /**
     * The catalog's dictionaries, asking GitHub when the saved list is a day old
     * (or when $refresh). Null when GitHub has never answered.
     *
     * @return list<array{id: string, words: string, definitions: string, name: string, entries: int, forms: int, bytes: int, size: int, sha256: string, date: string}>|null
     */
    public function list(int $now, bool $refresh = false): ?array
    {
        $saved = $this->saved();
        $checked = (int) $this->settings->get(self::CHECKED_KEY, '0');
        if ($saved === null || $refresh || $now - $checked > self::DAY) {
            try {
                $saved = $this->refresh($now);
            } catch (UpdateError | DictionaryError $error) {
                if ($saved === null) {
                    throw $error;
                }
                error_log('[Foliore] The list of dictionaries could not be updated: ' . $error->getMessage());
            }
        }
        return $saved;
    }

    /** The one dictionary $id of the catalog, or null. */
    public function find(string $id, int $now): ?array
    {
        foreach ($this->list($now) ?? [] as $entry) {
            if ($entry['id'] === $id) {
                return $entry;
            }
        }
        return null;
    }

    /** @return list<array<string, mixed>> */
    private function refresh(int $now): array
    {
        $answer = $this->github->get(self::url('catalog.json'), self::MAX_BYTES);
        if ($answer['status'] === 404) {
            throw new DictionaryError('The list of dictionaries is not on GitHub yet.', 'dictionaries_unavailable');
        }
        if ($answer['status'] !== 200) {
            throw new DictionaryError('GitHub answered ' . $answer['status'] . ' for the list of dictionaries.', 'dictionaries_unreachable');
        }
        $entries = self::parse($answer['body']);
        $this->settings->set(self::KEY, json_encode($entries, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->settings->set(self::CHECKED_KEY, (string) $now);
        return $entries;
    }

    /**
     * The list saved by the last answer of GitHub, without asking it.
     *
     * @return list<array<string, mixed>>|null
     */
    public function saved(): ?array
    {
        $json = $this->settings->get(self::KEY);
        if ($json === null) {
            return null;
        }
        $entries = json_decode($json, true);
        return is_array($entries) ? $entries : null;
    }

    /**
     * The catalog's entries that are whole and safe to use; others are left out.
     *
     * @return list<array<string, mixed>>
     */
    public static function parse(string $json): array
    {
        $catalog = json_decode($json, true);
        if (!is_array($catalog) || ($catalog['format'] ?? null) !== 1 || !is_array($catalog['dictionaries'] ?? null)) {
            throw new DictionaryError('The list of dictionaries on GitHub is not one Foliore reads.', 'dictionaries_unreachable');
        }
        $entries = [];
        foreach ($catalog['dictionaries'] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $id = $entry['id'] ?? null;
            $words = $entry['words'] ?? null;
            $definitions = $entry['definitions'] ?? null;
            if (!is_string($id) || preg_match(self::ID, $id) !== 1 || !is_string($words) || !is_string($definitions) || $id !== $words . '-' . $definitions
                || !is_string($entry['sha256'] ?? null) || preg_match('/^[0-9a-f]{64}$/', $entry['sha256']) !== 1
                || !is_int($entry['size'] ?? null) || !is_int($entry['bytes'] ?? null) || $entry['bytes'] <= 0 || $entry['bytes'] > self::MAX_DICTIONARY
                || $entry['size'] <= 0 || $entry['size'] > self::MAX_DICTIONARY) {
                continue;
            }
            $entries[] = [
                'id' => $id,
                'words' => $words,
                'definitions' => $definitions,
                'name' => mb_substr(is_string($entry['name'] ?? null) ? $entry['name'] : $id, 0, 200),
                'entries' => is_int($entry['entries'] ?? null) ? $entry['entries'] : 0,
                'forms' => is_int($entry['forms'] ?? null) ? $entry['forms'] : 0,
                'bytes' => $entry['bytes'],
                'size' => $entry['size'],
                'sha256' => $entry['sha256'],
                'date' => is_string($entry['date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $entry['date']) === 1 ? $entry['date'] : '',
            ];
        }
        usort($entries, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
        return $entries;
    }
}

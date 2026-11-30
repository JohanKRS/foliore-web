<?php

declare(strict_types=1);

namespace Foliore\Sync;

/** One immutable journal record: RemoteManifestJournal.Commit. */
final class Commit
{
    /** @param list<string> $parents */
    public function __construct(
        public readonly string $id,
        public readonly array $parents,
        public readonly JsonObject $manifest,
        public readonly int $schema = 1,
        public readonly string $epoch = '',
    ) {
    }

    /**
     * Decodes a record the way kotlinx decodes Commit (ignoreUnknownKeys,
     * defaults for schema and epoch). Returns null for anything kotlinx would
     * refuse; the caller treats that as a damaged record.
     */
    public static function decode(string $text): ?self
    {
        try {
            $value = Json::decode($text);
        } catch (\JsonException) {
            return null;
        }
        if (!$value instanceof JsonObject) {
            return null;
        }
        $id = $value->get('id');
        $parents = $value->get('parents');
        $manifest = $value->get('manifest');
        if (!is_string($id) || !is_array($parents) || !$manifest instanceof JsonObject) {
            return null;
        }
        foreach ($parents as $parent) {
            if (!is_string($parent)) {
                return null;
            }
        }
        $schema = 1;
        if ($value->has('schema')) {
            $literal = $value->get('schema');
            if (!$literal instanceof JsonNumber || preg_match('/^-?\d+$/', $literal->literal) !== 1) {
                return null;
            }
            $schema = (int) $literal->literal;
        }
        $epoch = '';
        if ($value->has('epoch')) {
            if (!is_string($value->get('epoch'))) {
                return null;
            }
            $epoch = $value->get('epoch');
        }
        return new self($id, $parents, $manifest, $schema, $epoch);
    }

    /** Json.encodeToString(commit) with encodeDefaults off: schema 1 and an empty epoch are left out. */
    public function encode(): string
    {
        $object = new JsonObject(['id' => $this->id, 'parents' => $this->parents, 'manifest' => $this->manifest]);
        if ($this->schema !== 1) {
            $object->set('schema', new JsonNumber((string) $this->schema));
        }
        if ($this->epoch !== '') {
            $object->set('epoch', $this->epoch);
        }
        return Json::encode($object);
    }

    /** @return list<JsonObject> */
    public function books(): array
    {
        return $this->manifest->objects('books');
    }
}

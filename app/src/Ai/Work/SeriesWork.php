<?php

declare(strict_types=1);

namespace Foliore\Ai\Work;

use Foliore\Ai\CoverDesign;
use Foliore\Http\HttpError;

/**
 * Covers for a series, in sets (the page's AiSeriesCoversDialog), done on
 * the server: the AI researches every book, chooses a theme for each new
 * set and plans it as a whole; then each set's first cover is drawn, and
 * every other cover of the set from that first one. A message is answered,
 * and what it asks for is drawn as new sets, or as some covers again in
 * their set. The first book is the model of every set. Sets asked for while
 * others are under way wait in line after them, from the same research.
 * A set redrawn from the books' current covers (current) has no research,
 * theme or plan: each cover is its book's own, in the style asked for.
 */
final class SeriesWork extends Work
{
    protected const FIRST = ['research', 'themes', 'plan'];
    /** The longest prompt kept with a cover; one is a few thousand characters. */
    private const MAX_SENT = 40000;
    /** 2: the list's pile is the books of one set, no longer the first book of each set. */
    protected const SUMMARY = 2;

    public function fresh(array $data): array
    {
        return self::base() + [
            'books' => self::books($data, $data['bookIds']),
            'titles' => self::titles($data),
            'language' => $data['uiLanguage'] ?? 'en',
            'sets' => [],
            'plans' => [],
            'models' => [],
            'touchUps' => [],
            'research' => [],
            // Started over by the person: every book is researched again, not taken from what was kept.
            'researchAgain' => ($data['anew'] ?? false) === true,
            'rejectedThemes' => [],
            'chat' => null,
            'counters' => ['set' => 0, 'message' => 0],
            'error' => null,
            'chatError' => null,
            'returned' => null,
        ];
    }

    public function act(array $state, string $action, array $data): array
    {
        if (is_array($data['books'] ?? null)) {
            $state['books'] = self::books($data, array_column($state['books'], 'id'));
        }
        if (is_array($data['titles'] ?? null)) {
            $state['titles'] = self::titles($data);
        }
        $state['language'] = $data['uiLanguage'] ?? $state['language'];
        if ($action === 'stop') {
            return $this->stop($state);
        }
        // New sets wait in line after the work under way; a message steers it.
        if (!in_array($action, ['ask', 'generate'], true) && self::active($state) !== []) {
            throw new HttpError(409, 'ai_busy', 'The AI is still at work in this conversation.');
        }
        $first = $state['books'][0]['id'];
        $set = is_string($data['set'] ?? null) ? self::set($state, $data['set']) : null;
        $state = match ($action) {
            'generate' => $this->generate($state, $data),
            'draw-planned' => $set === null ? throw new HttpError(404, 'not_found') : $this->drawPlanned($state, $set),
            'replan' => $set === null ? throw new HttpError(404, 'not_found') : $this->replan($state, $set),
            'discard-planned' => $set === null ? throw new HttpError(404, 'not_found') : $this->discardPlanned($state, $set),
            'ask' => $this->ask($state, $data),
            // A cover drawn again: a first cover alone (or its whole set when it failed), any other in its set.
            'redo' => $set === null ? throw new HttpError(404, 'not_found') : (match (true) {
                ($data['book'] ?? null) !== $first => $this->run($state, [], [['set' => $set['key'], 'book' => $data['book'], 'changes' => $set['changes'], 'style' => null]]),
                ($set['tiles'][$first]['state'] ?? null) === 'failed' => $this->run($state, [$set['key']], []),
                default => $this->run($state, [], [['set' => $set['key'], 'book' => $first, 'changes' => $set['changes'], 'style' => null]]),
            }),
            // The covers drawn from an earlier first cover, drawn again from the new one.
            'redo-stale' => $set === null ? throw new HttpError(404, 'not_found') : $this->run($state, [], array_map(
                static fn (string $book): array => ['set' => $set['key'], 'book' => $book, 'changes' => $set['changes'], 'style' => null],
                array_keys(array_filter($set['tiles'], static fn (array $tile): bool => ($tile['stale'] ?? false) === true)),
            )),
            'retry' => $this->retry($state),
            default => throw new HttpError(400, 'invalid_field', 'Unknown action.', ['field' => 'action']),
        };
        return $this->settle($state);
    }

    /** New sets from the person's choices, before the ones drawn; with planOnly, stops after planning for approval. */
    private function generate(array $state, array $data): array
    {
        $style = self::style($data);
        $picked = self::ids($data['picked'] ?? null, CoverDesign::MAX_REFERENCES);
        $cohesion = CoverDesign::cohesion($data['cohesion'] ?? null);
        $volumeNumbers = ($data['volumeNumbers'] ?? false) === true;
        $volumeStyle = CoverDesign::volumeStyle($data['volumeStyle'] ?? null);
        $current = ($data['current'] ?? false) === true;
        $planOnly = ($data['planOnly'] ?? false) === true && !$current;
        $keys = [];
        $fresh = [];
        for ($count = self::count($data['sets'] ?? null, CoverDesign::MAX_VERSIONS); $count > 0; $count--) {
            $fresh[] = $this->newSet($state, ['picked' => $picked, 'style' => $style, 'cohesion' => $cohesion, 'volumeNumbers' => $volumeNumbers, 'volumeStyle' => $volumeStyle,
                'current' => $current, 'planOnly' => $planOnly]);
            $keys[] = end($fresh)['key'];
        }
        $state['sets'] = [...$fresh, ...$state['sets']];
        if (!$planOnly) {
            $state = $this->logSets($state, $keys, $style, $picked, $cohesion, $volumeNumbers, $current, $volumeStyle);
        }
        return $this->run($state, $keys, []);
    }

    /** Logs newly drawn sets into the conversation (initializing it if first). */
    private function logSets(array $state, array $keys, array $style, array $picked, string $cohesion, bool $volumeNumbers, bool $current,
        string $volumeStyle = CoverDesign::VOLUME_STYLE_AUTO): array
    {
        $round = ['kind' => 'sets', 'key' => 'r' . $state['counters']['set'] . '-' . count($state['chat']['log'] ?? []), 'keys' => $keys];
        if ($state['chat'] === null) {
            $state['chat'] = ['context' => ['tags' => $style['tags'], 'notes' => $style['notes'], 'references' => $picked, 'images' => $style['images'], 'cohesion' => $cohesion,
                'volumeNumbers' => $volumeNumbers, 'volumeStyle' => $volumeStyle, 'current' => $current],
                'log' => [['kind' => 'sets', 'key' => 'r' . $state['counters']['set'], 'keys' => $keys, 'first' => true]]];
        } else {
            $state['chat']['log'][] = $round;
        }
        return $state;
    }

    /** Approves a planned set and draws its covers using the approved plan. */
    private function drawPlanned(array $state, array $set): array
    {
        if (($set['planOnly'] ?? false) !== true || !isset($state['plans'][$set['key']])) {
            throw new HttpError(409, 'conflict', 'This set has no plan waiting to be drawn.');
        }
        $state = $this->changeSet($state, $set['key'], static fn (array $one): array => ['planOnly' => false] + $one);
        $state = $this->logSets($state, [$set['key']], $set['style'], $set['picked'], $set['cohesion'], $set['volumeNumbers'], false,
            CoverDesign::volumeStyle($set['volumeStyle'] ?? null));
        return $this->run($state, [$set['key']], []);
    }

    /** Replaces a planned set's theme and plan with fresh ideas before drawing any cover. */
    private function replan(array $state, array $set): array
    {
        if (($set['planOnly'] ?? false) !== true) {
            throw new HttpError(409, 'conflict', 'Only planned sets can be replanned.');
        }
        $state = self::rememberRejected($state, $set);
        unset($state['plans'][$set['key']]);
        $state = $this->changeSet($state, $set['key'], static fn (array $one): array => ['theme' => null] + $one);
        return $this->run($state, [$set['key']], []);
    }

    /** Discards an un-drawn planned set cleanly without leaving entries in the conversation. */
    private function discardPlanned(array $state, array $set): array
    {
        if (($set['planOnly'] ?? false) !== true) {
            throw new HttpError(409, 'conflict', 'Only planned sets can be discarded.');
        }
        $state = self::rememberRejected($state, $set);
        unset($state['plans'][$set['key']]);
        $state['sets'] = array_values(array_filter($state['sets'], static fn (array $one): bool => $one['key'] !== $set['key']));
        return $state;
    }

    /** Every cover that failed: a set whose first cover failed is drawn again whole. */
    private function retry(array $state): array
    {
        $first = $state['books'][0]['id'];
        $whole = [];
        $covers = [];
        foreach ($state['sets'] as $set) {
            if (($set['planOnly'] ?? false) === true) {
                continue;
            }
            if ($set['tiles'][$first]['state'] === 'failed') {
                $whole[] = $set['key'];
            } elseif ($set['tiles'][$first]['state'] === 'done') {
                foreach ($set['tiles'] as $book => $tile) {
                    if ($tile['state'] === 'failed') {
                        $covers[] = ['set' => $set['key'], 'book' => (string) $book, 'changes' => $set['changes'], 'style' => null];
                    }
                }
            }
        }
        return $this->run($state, $whole, $covers);
    }

    /** A message to the AI. A message sent while the AI works steers it. */
    private function ask(array $state, array $data): array
    {
        if ($state['chat'] === null) {
            throw new HttpError(409, 'ai_no_conversation', 'The conversation starts with the first sets.');
        }
        [$text, $images] = self::message($data);
        if (self::active($state) !== []) {
            $state = $this->stop($state);
        }
        $key = 'm' . ++$state['counters']['message'];
        $state['chat']['log'][] = ['kind' => 'user', 'key' => $key, 'text' => $text, 'images' => $images];
        $state['chatError'] = null;
        $state['returned'] = null;
        $cohesion = CoverDesign::cohesion($data['cohesion'] ?? null, $state['chat']['context']['cohesion'] ?? CoverDesign::COHESION_COLLECTION);
        $volumeNumbers = array_key_exists('volumeNumbers', $data) ? ($data['volumeNumbers'] === true) : ($state['chat']['context']['volumeNumbers'] ?? false);
        $volumeStyle = CoverDesign::volumeStyle($data['volumeStyle'] ?? ($state['chat']['context']['volumeStyle'] ?? null));
        $this->add($state, ['type' => 'chat', 'message' => $key, 'style' => self::style(is_array($data['style'] ?? null) ? $data['style'] : []),
            'picked' => self::ids($data['picked'] ?? null, CoverDesign::MAX_REFERENCES), 'cohesion' => $cohesion, 'volumeNumbers' => $volumeNumbers, 'volumeStyle' => $volumeStyle]);
        return $state;
    }

    /**
     * The work of sets drawn whole and of some covers drawn again: the
     * research of the books not researched yet, the themes and plans of
     * the whole sets, their first covers, then the others of each set from
     * its first one. A first cover drawn again alone leaves the covers drawn
     * from the earlier one marked, to draw again from the new one.
     *
     * @param list<string> $whole the keys of the sets drawn whole
     * @param list<array{set: string, book: string, changes: ?array, style: ?array}> $covers
     */
    private function run(array $state, array $whole, array $covers): array
    {
        $first = $state['books'][0]['id'];
        $bookIds = array_column($state['books'], 'id');
        $covers = array_values(array_filter($covers, static fn (array $cover): bool => in_array($cover['book'], $bookIds, true)));
        if ($whole === [] && $covers === []) {
            return $state;
        }
        $state['error'] = null;
        foreach ($state['sets'] as $index => $set) {
            foreach ($set['tiles'] as $book => $tile) {
                $asked = in_array($set['key'], $whole, true) || array_filter($covers, static fn (array $cover): bool => $cover['set'] === $set['key'] && $cover['book'] === (string) $book) !== [];
                if ($asked) {
                    $state['sets'][$index]['tiles'][$book] = ['state' => 'pending'];
                }
            }
        }
        $after = [];
        // A set redrawn from the books' current covers needs nothing researched, themed or planned.
        $designed = array_values(array_filter($whole, static fn (string $key): bool => !self::fromCurrent(self::set($state, $key))));
        if ($designed !== []) {
            // A book being researched for sets asked for before is not researched again: these wait for it.
            $researching = array_column(self::active($state, 'research'), 'id', 'book');
            foreach ($bookIds as $book) {
                if (!array_key_exists($book, $state['research'])) {
                    $after[] = $researching[$book] ?? $this->add($state, ['type' => 'research', 'book' => $book]);
                }
            }
            $themeless = array_values(array_filter($designed, fn (string $key): bool => self::set($state, $key)['theme'] === null && self::set($state, $key)['changes'] === null));
            if ($themeless !== []) {
                $after = [$this->add($state, ['type' => 'themes', 'sets' => $themeless], $after)];
            }
        }
        $heads = [];
        foreach ($whole as $key) {
            unset($state['models'][$key], $state['touchUps'][$key]);
            $currentSet = self::set($state, $key);
            $plan = match (true) {
                self::fromCurrent($currentSet) => [],
                array_key_exists($key, $state['plans']) => $after,
                default => [$this->add($state, ['type' => 'plan', 'set' => $key], $after)],
            };
            if (($currentSet['planOnly'] ?? false) === true) {
                continue;
            }
            $heads[$key] = $this->add($state, ['type' => 'draw', 'set' => $key, 'book' => $first, 'changes' => null, 'style' => null], $plan);
        }
        $keep = [];
        foreach ($covers as $cover) {
            $keep[$cover['set']][] = $cover['book'];
        }
        foreach ($covers as $cover) {
            if ($cover['book'] === $first) {
                $heads[$cover['set']] = $this->add($state, ['type' => 'draw', 'set' => $cover['set'], 'book' => $first, 'changes' => $cover['changes'],
                    'style' => $cover['style'], 'alone' => true, 'keep' => $keep[$cover['set']]]);
            }
        }
        foreach ($whole as $key) {
            if (!isset($heads[$key])) {
                continue;
            }
            // Covers only made better, asked nothing, need not wait for the first one: none follows it.
            $alone = self::plain(self::set($state, $key), null);
            foreach (array_slice($bookIds, 1) as $book) {
                $this->add($state, ['type' => 'draw', 'set' => $key, 'book' => $book, 'changes' => null, 'style' => null], $alone ? [] : [$heads[$key]]);
            }
        }
        foreach ($covers as $cover) {
            if ($cover['book'] !== $first) {
                $this->add($state, ['type' => 'draw', 'set' => $cover['set'], 'book' => $cover['book'], 'changes' => $cover['changes'], 'style' => $cover['style']],
                    isset($heads[$cover['set']]) ? [$heads[$cover['set']]] : []);
            }
        }
        return $state;
    }

    public function execute(array $item, array $state, callable $ask): array
    {
        switch ($item['type']) {
            case 'research':
                $book = self::book($state, $item['book']);
                $again = ($state['researchAgain'] ?? false) === true ? ['again' => true] : [];
                return self::lenient(static function () use ($ask, $book, $state, $again): array {
                    $research = $ask('ai/cover-brief', ['id' => $book['id'], 'metadata' => $book['metadata'], 'uiLanguage' => $state['language']] + $again);
                    return ['brief' => $research['brief'] ?? null] + self::search($research);
                }, ['brief' => null]);
            case 'themes':
                $set = self::set($state, $item['sets'][0]);
                // With what each was about (and any replaced/discarded planned concepts), so new sets take other directions.
                $drawn = [];
                foreach (array_reverse($state['sets']) as $one) {
                    $drawn[] = self::previousDesign($state, $one);
                }
                $drawn = CoverDesign::drawnThemes(array_merge($drawn, $state['rejectedThemes'] ?? []));
                return self::lenient(static fn (): array => $ask('ai/cover-themes', self::compact([
                    'books' => self::researched($state), 'count' => count($item['sets']), 'sets' => true,
                    'cohesion' => $set['cohesion'] ?? CoverDesign::COHESION_COLLECTION,
                    'ratio' => $set['style']['ratio'] ?? null,
                    'tags' => $set['style']['tags'], 'notes' => $set['style']['notes'], 'images' => $set['style']['images'],
                    'references' => $set['picked'] === [] ? null : $set['picked'], 'drawn' => $drawn === [] ? null : $drawn,
                    'uiLanguage' => $state['language'],
                ])), ['themes' => null]);
            case 'plan':
                // A set whose plan fails is drawn without one; only a failure every request would meet stops it.
                $set = self::set($state, $item['set']);
                try {
                    return $ask('ai/cover-plan', self::compact([
                        'books' => self::researched($state), 'theme' => $set['theme'], 'changes' => $set['changes'],
                        'cohesion' => $set['cohesion'] ?? CoverDesign::COHESION_COLLECTION,
                        'volumeNumbers' => ($set['volumeNumbers'] ?? false) === true,
                        'volumeStyle' => $set['volumeStyle'] ?? null,
                        'ratio' => $set['style']['ratio'] ?? null,
                        'tags' => $set['style']['tags'], 'notes' => $set['style']['notes'], 'images' => $set['style']['images'],
                        'references' => $set['picked'] === [] ? null : $set['picked'],
                    ]));
                } catch (HttpError $error) {
                    if (in_array($error->errorCode, self::FINAL, true)) {
                        throw $error;
                    }
                    return ['plan' => null, 'failure' => self::failure($error)];
                }
            case 'draw':
                $set = self::set($state, $item['set']) ?? throw new HttpError(409, 'ai_stopped', 'This set is no longer there.');
                $book = self::book($state, $item['book']);
                $first = $state['books'][0]['id'];
                $style = $item['style'] ?? $set['style'];
                $current = self::fromCurrent($set);
                // Whether the set's first cover was only made better, which the others then are too, without following it.
                $touchUp = $current && $item['book'] !== $first && $item['changes'] === null
                    ? ($state['touchUps'][$set['key']] ?? (self::plain($set, $style) ? true : null)) : null;
                // The covers chosen from the library are the look of a new set; one redrawn from the current covers still follows its first cover.
                $model = $item['book'] === $first || ($set['picked'] !== [] && !$current) || $touchUp === true ? null : ($state['models'][$set['key']] ?? null);
                $volumeNumbers = array_key_exists('volumeNumbers', $set) ? ($set['volumeNumbers'] === true) : null;
                return $ask('ai/generate-cover', self::compact([
                    'id' => $book['id'], 'metadata' => $book['metadata'], 'theme' => $set['theme'], 'brief' => $state['research'][$book['id']] ?? null,
                    'tags' => $style['tags'], 'notes' => $style['notes'], 'images' => $style['images'],
                    // Every cover of a set has the set's proportions, also one drawn again with other words.
                    'ratio' => $set['style']['ratio'] ?? null,
                    'set' => $state['titles'] === [] ? null : $state['titles'], 'review' => true, 'uiLanguage' => $state['language'],
                    'cohesion' => $set['cohesion'] ?? CoverDesign::COHESION_UNIFORM,
                    'volumeNumbers' => $volumeNumbers,
                    'volumeStyle' => $set['volumeStyle'] ?? null,
                    'plan' => $state['plans'][$set['key']] ?? null,
                    'model' => $model === null ? null : ['book' => $first] + $model,
                    'references' => $set['picked'] === [] ? null : $set['picked'],
                    // A set redrawn from the current covers has no plan to carry what the conversation asked: each cover takes it.
                    'changes' => $item['changes'] ?? ($current ? $set['changes'] : null),
                    'current' => $current ? true : null,
                    'scale' => $current ? ($set['style']['scale'] ?? null) : null,
                    'touchUp' => $touchUp,
                ]));
            case 'chat':
                $chat = $state['chat'];
                return $ask('ai/series-cover-chat', self::compact([
                    'books' => array_map(static fn (array $book): array => ['id' => $book['id'], 'metadata' => $book['metadata']], $state['books']),
                    'tags' => $chat['context']['tags'], 'notes' => $chat['context']['notes'],
                    'cohesion' => $chat['context']['cohesion'] ?? CoverDesign::COHESION_UNIFORM,
                    'volumeNumbers' => array_key_exists('volumeNumbers', $chat['context']) ? ($chat['context']['volumeNumbers'] === true) : null,
                    'volumeStyle' => $chat['context']['volumeStyle'] ?? null,
                    'references' => $chat['context']['references'] === [] ? null : $chat['context']['references'],
                    'images' => $chat['context']['images'], 'uiLanguage' => $state['language'],
                    'current' => ($chat['context']['current'] ?? false) === true ? true : null,
                    'log' => $this->sent($state, $item['message']),
                ]));
        }
        throw new \LogicException('No such item: ' . $item['type']);
    }

    protected function applied(array $state, array $item, ?array $result, ?array $failure): array
    {
        $current = $item['run'] === $state['run'];
        switch ($item['type']) {
            case 'research':
                if ($failure === null) {
                    $state['research'][$item['book']] = $result['brief'] ?? null;
                    // What Gemini found on Google for the books shows with the series' covers.
                    $state['search'] = self::search(['search' => $state['search'] ?? []], $result)['search'] ?? [];
                }
                break;
            case 'themes':
                if ($current && $failure === null) {
                    $themes = is_array($result['themes'] ?? null) ? array_values($result['themes']) : [];
                    foreach ($item['sets'] as $index => $key) {
                        if (is_array($themes[$index] ?? null)) {
                            $state = $this->changeSet($state, $key, static fn (array $set): array => ['theme' => $themes[$index]] + $set);
                        }
                    }
                }
                break;
            case 'plan':
                if ($failure === null && is_array($result['plan'] ?? null)) {
                    $state['plans'][$item['set']] = $result['plan'];
                }
                if ($current && is_array($result['failure'] ?? null)) {
                    $state['error'] = $result['failure'];
                }
                if ((self::set($state, $item['set'])['planOnly'] ?? false) === true) {
                    $tileState = isset($state['plans'][$item['set']]) ? 'planned' : 'failed';
                    $state = $this->changeSet($state, $item['set'], static fn (array $set): array => [
                        'tiles' => array_fill_keys(array_keys($set['tiles']), ['state' => $tileState]),
                    ] + $set);
                }
                break;
            case 'draw':
                return $this->drawn($state, $item, $result, $failure, $current);
            case 'chat':
                // Stopped, or another message came meanwhile: the answer is left, and the message stays.
                if (!$current || $failure !== null && !self::shown($failure)) {
                    return $state;
                }
                return $failure !== null ? $this->unsent($state, $item['message'], $failure) : $this->answered($state, $item, $result['answer'] ?? []);
        }
        if ($current && self::shown($failure)) {
            $state['error'] = $failure;
        }
        return $state;
    }

    /** A cover drawn, or not: the first one is the model of its set's others. Drawn, and paid for: shown even when the work was stopped meanwhile. */
    private function drawn(array $state, array $item, ?array $result, ?array $failure, bool $current): array
    {
        $first = $state['books'][0]['id'];
        $candidate = $result['candidate'] ?? null;
        $set = self::set($state, $item['set']);
        if ($set === null) {
            return $state;
        }
        if ($failure !== null || !is_array($candidate)) {
            $state = $this->changeSet($state, $item['set'], static function (array $set) use ($item): array {
                $set['tiles'][$item['book']] = ['state' => 'failed'];
                return $set;
            });
            if ($current && self::shown($failure)) {
                $state['error'] = $failure;
            }
            return $state;
        }
        $label = $item['changes'] !== null && $item['changes'] !== $set['changes'] ? ($item['changes']['label'] ?? null) : null;
        $sent = self::sentOf($result['sent'] ?? null);
        $state = $this->changeSet($state, $item['set'], static function (array $set) use ($item, $candidate, $label, $first, $sent): array {
            $set['tiles'][$item['book']] = self::compact(['state' => 'done', 'candidate' => $candidate, 'references' => $set['picked'] !== [], 'label' => $label,
                'sent' => $sent]);
            // The covers drawn from the earlier first cover are marked, to draw again from the new one.
            if (($item['alone'] ?? false) === true && ($set['picked'] === [] || self::fromCurrent($set))) {
                foreach ($set['tiles'] as $book => $tile) {
                    if ((string) $book !== $first && !in_array((string) $book, $item['keep'] ?? [], true) && $tile['state'] === 'done') {
                        $set['tiles'][$book]['stale'] = true;
                    }
                }
            }
            return $set;
        });
        if ($item['book'] === $first) {
            $state['models'][$item['set']] = ['candidate' => $candidate['id'], 'history' => $candidate['history'] ?? null];
            if (is_bool($result['touchUp'] ?? null)) {
                $state['touchUps'][$item['set']] = $result['touchUp'];
            }
        }
        return $state;
    }

    /** The AI's answer to a message: new sets, or some covers again in their set. */
    private function answered(array $state, array $item, array $answer): array
    {
        $given = [];
        foreach ($state['chat']['log'] as $entry) {
            if (($entry['key'] ?? null) === $item['message']) {
                $given = array_column($entry['images'], 'id');
            }
        }
        $byNumber = array_column($state['sets'], null, 'number');
        $bookIds = array_column($state['books'], 'id');
        $whole = [];
        $covers = [];
        $touched = [];
        $fresh = [];
        foreach (is_array($answer['redraw'] ?? null) ? $answer['redraw'] : [] as $asked) {
            $base = is_int($asked['set'] ?? null) ? ($byNumber[$asked['set']] ?? null) : null;
            $changes = ['from' => $base['number'] ?? 0, 'keep' => $asked['keep'] ?? '', 'change' => $asked['change'] ?? '', 'label' => $asked['label'] ?? ''];
            $books = is_array($asked['books'] ?? null) ? $asked['books'] : [];
            if ($base !== null && $books !== []) {
                // Some covers again, in their set, with the images of the message.
                foreach ($books as $number) {
                    if (is_int($number) && isset($bookIds[$number - 1])) {
                        $covers[] = ['set' => $base['key'], 'book' => $bookIds[$number - 1], 'changes' => $changes, 'style' => self::withImages($base['style'], $given)];
                    }
                }
                if (!in_array($base['key'], $touched, true)) {
                    $touched[] = $base['key'];
                }
            } else {
                $set = $this->newSet($state, [
                    'theme' => $base['theme'] ?? null, 'picked' => $base['picked'] ?? $item['picked'],
                    // Drawn from the books' current covers when the AI says so, or when the set it comes from was.
                    'current' => ($asked['current'] ?? false) === true || self::fromCurrent($base),
                    'cohesion' => $base['cohesion'] ?? ($item['cohesion'] ?? CoverDesign::COHESION_COLLECTION),
                    'volumeNumbers' => $base['volumeNumbers'] ?? ($item['volumeNumbers'] ?? false),
                    'volumeStyle' => $base['volumeStyle'] ?? ($item['volumeStyle'] ?? CoverDesign::VOLUME_STYLE_AUTO),
                    'style' => self::withImages($base['style'] ?? $item['style'], $given), 'from' => $base['number'] ?? 0, 'label' => (string) ($asked['label'] ?? ''), 'changes' => $changes,
                ]);
                // A whole revised set asked for in the conversation is planned freshly with keep + change so its palette,
                // composition and scenes stay coherent instead of fighting an earlier plan.
                $fresh[] = $set;
                $whole[] = $set['key'];
            }
        }
        $reply = ['kind' => 'assistant', 'key' => 'm' . ++$state['counters']['message'], 'text' => (string) ($answer['reply'] ?? ''), 'redraw' => $answer['redraw'] ?? []]
            + (is_array($answer['preset'] ?? null) ? ['preset' => $answer['preset']] : []) + self::search($answer);
        $state['chat']['log'][] = $reply;
        $shown = [...$whole, ...$touched];
        if ($shown === []) {
            return $state;
        }
        $state['chat']['log'][] = ['kind' => 'sets', 'key' => 'r' . $state['counters']['set'] . '-' . $reply['key'], 'keys' => $shown, 'after' => true];
        $state['sets'] = [...$fresh, ...$state['sets']];
        return $this->run($state, $whole, $covers);
    }

    /** A message the AI could not answer goes back to the page's box, to send again, with its images. */
    private function unsent(array $state, string $key, array $failure): array
    {
        foreach ($state['chat']['log'] as $index => $entry) {
            if (($entry['key'] ?? null) === $key) {
                $state['returned'] = ['key' => $key, 'text' => $entry['text'], 'images' => $entry['images']];
                array_splice($state['chat']['log'], $index, 1);
                break;
            }
        }
        $state['chatError'] = $failure;
        return $state;
    }

    /**
     * The conversation as the route reads it, up to the message answered:
     * each set once, where it was first shown, with its covers as they are
     * now; the messages and answers as they were.
     */
    private function sent(array $state, string $message): array
    {
        $byKey = array_column($state['sets'], null, 'key');
        $seen = [];
        $log = [];
        foreach ($state['chat']['log'] as $entry) {
            if ($entry['kind'] === 'user') {
                $log[] = self::compact(['kind' => 'user', 'text' => $entry['text'], 'images' => $entry['images'] === [] ? null : array_column($entry['images'], 'id')]);
                if ($entry['key'] === $message) {
                    break;
                }
                continue;
            }
            if ($entry['kind'] === 'assistant') {
                $log[] = ['kind' => 'assistant', 'text' => $entry['text'], 'redraw' => $entry['redraw']]
                    + (is_array($entry['preset'] ?? null) ? ['preset' => $entry['preset']] : []);
                continue;
            }
            $sets = [];
            foreach ($entry['keys'] as $key) {
                $set = $byKey[$key] ?? null;
                if ($set === null || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $covers = [];
                foreach ($state['books'] as $index => $book) {
                    $tile = $set['tiles'][$book['id']] ?? null;
                    if (($tile['state'] ?? null) === 'done') {
                        $review = $tile['candidate']['review'] ?? null;
                        $covers[] = self::compact(['book' => $index + 1, 'history' => $tile['candidate']['history'] ?? null,
                            'review' => is_array($review) ? ['verdict' => $review['verdict'] ?? null, 'note' => $review['note'] ?? null] : null]);
                    }
                }
                if ($covers !== []) {
                    $sets[] = self::compact(['number' => $set['number'], 'from' => $set['from'] ?: null,
                        'label' => ($set['label'] ?: null) ?? ($set['theme']['name'] ?? null) ?? (self::fromCurrent($set) ? 'redrawn from the books\' current covers' : null), 'covers' => $covers]);
                }
            }
            if ($sets !== []) {
                $log[] = ['kind' => 'sets', 'sets' => $sets];
            }
        }
        return self::lastEntries($log);
    }

    /**
     * The covers used as the books' covers, the last one of each book: the
     * page shows them as applied, and does not offer them again.
     */
    public function markApplied(array $state, array $data): array
    {
        $applied = $state['applied'] ?? [];
        foreach (is_array($data['covers'] ?? null) ? $data['covers'] : [] as $book => $candidate) {
            foreach ($state['sets'] as $set) {
                $tile = $set['tiles'][(string) $book] ?? null;
                if (is_string($candidate) && ($tile['state'] ?? null) === 'done' && ($tile['candidate']['id'] ?? null) === $candidate) {
                    $applied[(string) $book] = $candidate;
                    break;
                }
            }
        }
        $state['applied'] = $applied;
        return $state;
    }

    public function view(array $state): array
    {
        return [
            'bookIds' => array_column($state['books'], 'id'),
            // What drew each cover stays here, and is asked for when the person opens it (sent): the page only learns it is there.
            // A set of the books' own covers only made better says so, once its first cover is drawn, or as asked.
            'sets' => array_map(static fn (array $set): array => ['tiles' => (object) array_map(
                static fn (array $tile): array => isset($tile['sent']) ? ['sent' => true] + $tile : $tile,
                $set['tiles'],
            ), 'touchUp' => $state['touchUps'][$set['key']] ?? (self::plain($set, null) ? true : null),
                'plan' => $state['plans'][$set['key']] ?? null] + $set, $state['sets']),
            'applied' => (object) ($state['applied'] ?? []),
            'chat' => $state['chat'],
            'search' => $state['search'] ?? [],
            'busy' => $this->busy($state),
            'error' => $state['error'],
            'chatError' => $state['chatError'],
            'returned' => $state['returned'],
        ];
    }

    protected function busy(array $state): mixed
    {
        $active = self::active($state);
        $types = array_column($active, 'type');
        if (in_array('chat', $types, true)) {
            return 'chat';
        }
        // Covers being drawn are what is shown while the sets asked for after them wait or are planned.
        if (array_filter($active, static fn (array $item): bool => $item['type'] === 'draw' && $item['state'] === 'running') !== []) {
            return 'drawing';
        }
        if (in_array('research', $types, true)) {
            $research = array_filter($state['work'], static fn (array $item): bool => $item['type'] === 'research' && $item['run'] === $state['run']);
            return ['research' => count(array_filter($research, static fn (array $item): bool => $item['state'] === 'done' || $item['state'] === 'failed')),
                'total' => count($state['books'])];
        }
        if (in_array('themes', $types, true)) {
            return ['themes' => count($active[array_search('themes', $types, true)]['sets'])];
        }
        if (in_array('plan', $types, true)) {
            return ['planning' => count(array_filter($types, static fn (string $type): bool => $type === 'plan'))];
        }
        return in_array('draw', $types, true) ? 'drawing' : null;
    }

    protected function progress(array $state): array
    {
        $busy = $this->busy($state);
        if (is_array($busy) && isset($busy['research'])) {
            return ['what' => 'research', 'done' => $busy['research'], 'total' => $busy['total']];
        }
        if ($busy !== 'drawing') {
            return ['what' => is_array($busy) ? (isset($busy['themes']) ? 'themes' : 'planning') : ($busy ?? 'drawing')];
        }
        $done = 0;
        $total = 0;
        foreach ($state['sets'] as $set) {
            if (($set['planOnly'] ?? false) === true) {
                continue;
            }
            foreach ($set['tiles'] as $tile) {
                $total++;
                $done += in_array($tile['state'], ['done', 'failed'], true) ? 1 : 0;
            }
        }
        return ['what' => 'drawing', 'done' => $done, 'total' => $total];
    }

    protected function summary(array $state): array
    {
        // The list shows the series as a pile of its books: the first covers of the newest set with any drawn.
        $covers = [];
        foreach ($state['sets'] as $set) {
            foreach ($state['books'] as $book) {
                $history = $set['tiles'][$book['id']]['candidate']['history'] ?? null;
                if (is_string($history) && count($covers) < 3) {
                    $covers[] = $history;
                }
            }
            if ($covers !== []) {
                break;
            }
        }
        $last = $state['chat'] === null ? null : end($state['chat']['log']);
        $said = match ($last['kind'] ?? null) {
            'user' => ['who' => 'me', 'text' => mb_substr($last['text'], 0, 200)],
            'assistant' => ['who' => 'ai', 'text' => mb_substr($last['text'], 0, 200)],
            'sets' => ['who' => 'ai', 'sets' => count($last['keys'])],
            default => [],
        };
        return $said + ['covers' => $covers, 'failed' => $state['error'] !== null || $state['chatError'] !== null];
    }

    /**
     * What drew a cover, as the image model got it: the prompt word for
     * word, and how many images of each kind went with it.
     *
     * @return array{text: string, current?: int, model?: int, references?: int, pasted?: int}|null
     */
    private static function sentOf(mixed $sent): ?array
    {
        if (!is_array($sent) || !is_string($sent['text'] ?? null) || $sent['text'] === '') {
            return null;
        }
        $kept = ['text' => mb_substr($sent['text'], 0, self::MAX_SENT)];
        foreach (['current', 'model', 'references', 'pasted'] as $kind) {
            if (is_int($sent[$kind] ?? null) && $sent[$kind] > 0) {
                $kept[$kind] = min($sent[$kind], 16);
            }
        }
        return $kept;
    }

    /** What drew one cover of a set, for the person to read: null when it was drawn before it was kept, or is being drawn again. */
    public function promptOf(array $state, string $set, string $book): ?array
    {
        $tile = self::set($state, $set)['tiles'][$book] ?? null;
        return ($tile['state'] ?? null) === 'done' && is_array($tile['sent'] ?? null) ? $tile['sent'] : null;
    }

    /** Art-direction source of a series set (and optional representative book), for distilling a reusable style preset. */
    public function presetSourceOf(array $state, string $setKey, ?string $bookId = null): ?array
    {
        $set = self::set($state, $setKey);
        if ($set === null) {
            return null;
        }
        $chosenBook = null;
        $tile = null;
        if ($bookId !== null && ($set['tiles'][$bookId]['state'] ?? null) === 'done') {
            $chosenBook = $bookId;
            $tile = $set['tiles'][$bookId];
        } else {
            foreach ($set['tiles'] as $id => $one) {
                if (($one['state'] ?? null) === 'done') {
                    $chosenBook = (string) $id;
                    $tile = $one;
                    break;
                }
            }
        }
        $plan = is_array($state['plans'][$setKey] ?? null) ? $state['plans'][$setKey] : null;
        $planCover = null;
        if ($plan !== null && $chosenBook !== null) {
            foreach (is_array($plan['covers'] ?? null) ? $plan['covers'] : [] as $cover) {
                if (($cover['bookId'] ?? null) === $chosenBook) {
                    $planCover = $cover;
                    break;
                }
            }
        }
        return [
            'bookId' => $chosenBook,
            'tags' => $set['style']['tags'] ?? [],
            'notes' => $set['style']['notes'] ?? null,
            'changes' => $set['changes'] ?? null,
            'theme' => $set['theme'] ?? null,
            'plan' => $plan,
            'planCover' => $planCover,
            'cohesion' => $set['cohesion'] ?? null,
            'history' => is_string($tile['candidate']['history'] ?? null) ? $tile['candidate']['history'] : null,
            'candidateId' => is_string($tile['candidate']['id'] ?? null) ? $tile['candidate']['id'] : null,
        ];
    }

    /** A set's lettering and layout live in its plan, not the two-field theme. */
    private static function previousDesign(array $state, array $set): array
    {
        $plan = $state['plans'][$set['key']] ?? [];
        return [
            'name' => $set['theme']['name'] ?? $set['label'] ?? '',
            'idea' => $set['theme']['idea'] ?? $plan['concept'] ?? '',
            'composition' => $plan['layout'] ?? '',
            'typography' => $plan['typography'] ?? '',
        ];
    }

    private static function rememberRejected(array $state, array $set): array
    {
        $list = is_array($state['rejectedThemes'] ?? null) ? $state['rejectedThemes'] : [];
        $list[] = self::previousDesign($state, $set);
        $state['rejectedThemes'] = CoverDesign::drawnThemes($list);
        return $state;
    }

    /** A new set, every cover still to draw. */
    private function newSet(array &$state, array $fields): array
    {
        $number = ++$state['counters']['set'];
        return $fields + [
            'key' => 's' . $number, 'number' => $number, 'theme' => null, 'picked' => [], 'cohesion' => CoverDesign::COHESION_COLLECTION, 'volumeNumbers' => false,
            'volumeStyle' => CoverDesign::VOLUME_STYLE_AUTO, 'current' => false,
            'planOnly' => false,
            'style' => ['tags' => [], 'notes' => null, 'images' => null],
            'from' => 0, 'label' => '', 'changes' => null,
            'tiles' => array_fill_keys(array_column($state['books'], 'id'), ['state' => 'pending']),
        ];
    }

    private static function set(array $state, string $key): ?array
    {
        foreach ($state['sets'] as $set) {
            if ($set['key'] === $key) {
                return $set;
            }
        }
        return null;
    }

    /**
     * Whether a set redrawn from the books' current covers asks nothing of
     * them (no style, words, images, covers to follow or changes), so each
     * is only made better.
     */
    private static function plain(?array $set, ?array $style): bool
    {
        $style ??= $set['style'] ?? [];
        return self::fromCurrent($set) && $set['picked'] === [] && $set['changes'] === null
            && ($style['tags'] ?? []) === [] && ($style['notes'] ?? null) === null && ($style['images'] ?? null) === null;
    }

    /** Whether a set is redrawn from the books' current covers; a set kept before there was such a set is not. */
    private static function fromCurrent(?array $set): bool
    {
        return ($set['current'] ?? false) === true;
    }

    private function changeSet(array $state, string $key, callable $change): array
    {
        foreach ($state['sets'] as $index => $set) {
            if ($set['key'] === $key) {
                $state['sets'][$index] = $change($set);
            }
        }
        return $state;
    }

    private static function book(array $state, string $id): array
    {
        foreach ($state['books'] as $book) {
            if ($book['id'] === $id) {
                return $book;
            }
        }
        throw new HttpError(404, 'book_not_found');
    }

    /** Every book of the series, with its research, as the themes and the plans read them. */
    private static function researched(array $state): array
    {
        return array_map(static fn (array $book): array => self::compact(['id' => $book['id'], 'metadata' => $book['metadata'], 'brief' => $state['research'][$book['id']] ?? null]),
            $state['books']);
    }

    /**
     * The books of the series, in the page's order (the first is every set's
     * model), each with its details as the page sent them.
     *
     * @param list<string> $ids
     */
    private static function books(array $data, array $ids): array
    {
        $sent = [];
        foreach (is_array($data['books'] ?? null) ? $data['books'] : [] as $book) {
            if (is_array($book) && is_string($book['id'] ?? null) && is_array($book['metadata'] ?? null)) {
                $sent[$book['id']] = \Foliore\Metadata\Fields::sanitize($book['metadata']);
            }
        }
        $books = [];
        foreach ($ids as $id) {
            if (!isset($sent[$id])) {
                throw new HttpError(400, 'invalid_field', 'books must give the details of every book.', ['field' => 'books']);
            }
            $books[] = ['id' => $id, 'metadata' => $sent[$id]];
        }
        return $books;
    }

    /** @return list<string> */
    private static function titles(array $data): array
    {
        $titles = [];
        foreach (is_array($data['titles'] ?? null) ? array_slice($data['titles'], 0, 40) : [] as $title) {
            if (is_string($title) && trim($title) !== '') {
                $titles[] = mb_substr(trim($title), 0, 300);
            }
        }
        return $titles;
    }
}

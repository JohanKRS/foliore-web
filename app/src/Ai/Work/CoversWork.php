<?php

declare(strict_types=1);

namespace Foliore\Ai\Work;

use Foliore\Ai\CoverDesign;
use Foliore\Http\HttpError;

/**
 * New covers for one book, and the conversation beside them (the page's
 * AiCoverDialog), done on the server: the AI researches the book, chooses a
 * theme for each version, and the versions are drawn two at a time; a
 * message is answered, and what it asks to draw again is drawn as new
 * versions. Covers asked for while others are under way wait in line after
 * them, from the same research. Versions redrawn from the book's current
 * cover (current) have no research or theme: each is that cover in the
 * style asked for. The page shows the state as it was kept there before.
 */
final class CoversWork extends Work
{
    protected const FIRST = ['research', 'themes'];
    /** The longest prompt kept with a cover; one is a few thousand characters. */
    private const MAX_SENT = 40000;

    public function fresh(array $data): array
    {
        return self::base() + [
            'bookId' => $data['bookIds'][0],
            'draft' => $data['metadata'] ?? [],
            'language' => $data['uiLanguage'] ?? 'en',
            'options' => [],
            'chat' => null,
            'research' => null,
            // Started over by the person: the book is researched again, not taken from what was kept.
            'researchAgain' => ($data['anew'] ?? false) === true,
            'rejectedThemes' => [],
            'drawing' => [],
            'counters' => ['number' => 0, 'round' => 0, 'message' => 0],
            'error' => null,
            'chatError' => null,
            'returned' => null,
        ];
    }

    public function act(array $state, string $action, array $data): array
    {
        if (is_array($data['metadata'] ?? null)) {
            $state['draft'] = $data['metadata'];
        }
        $state['language'] = $data['uiLanguage'] ?? $state['language'];
        return match ($action) {
            'generate' => $this->settle($this->generate($state, $data)),
            'draw-planned' => $this->settle($this->drawPlanned($state, $data)),
            'replan' => $this->settle($this->replan($state, $data)),
            'discard-planned' => $this->settle($this->discardPlanned($state, $data)),
            'ask' => $this->settle($this->ask($state, $data)),
            'stop' => $this->stop($state),
            default => throw new HttpError(400, 'invalid_field', 'Unknown action.', ['field' => 'action']),
        };
    }

    /**
     * New versions from the person's choices, after the ones drawn before;
     * the conversation shows them too. Asked for while the AI is at work,
     * they wait in line: their themes are chosen from the research under
     * way, which is not done again, and they are drawn as soon as a process
     * is free. With planOnly, themes are planned and paused for approval
     * before any image is drawn.
     */
    private function generate(array $state, array $data): array
    {
        $style = self::style($data);
        $picked = self::ids($data['picked'] ?? null, CoverDesign::MAX_REFERENCES);
        $current = ($data['current'] ?? false) === true;
        $planOnly = ($data['planOnly'] ?? false) === true && !$current;
        $follow = ($data['follow'] ?? false) === true && $picked === [] && !$current;
        $count = self::count($data['versions'] ?? null, CoverDesign::MAX_VERSIONS);
        $round = 'r' . ++$state['counters']['round'];
        $pending = [];
        for ($index = 0; $index < $count; $index++) {
            $pending[] = self::option($round . '-' . $index, ++$state['counters']['number'], $round, $picked, $follow, $style, $current, $planOnly);
        }
        $queued = self::active($state) !== [];
        $state['options'] = [...$pending, ...$state['options']];
        if (!$planOnly) {
            $state['drawing'] = [...($queued ? $state['drawing'] : []), ...array_column($pending, 'key')];
        }
        $state['error'] = null;
        if ($current) {
            // The book's own cover in the style asked for: nothing to research, no themes; the conversation shows the round now.
            $state = $this->themed($state, $round, []);
            foreach ($pending as $option) {
                $this->add($state, ['type' => 'draw', 'key' => $option['key']]);
            }
            return $state;
        }
        $research = self::active($state, 'research')[0]['id'] ?? $this->add($state, ['type' => 'research']);
        $themes = $this->add($state, ['type' => 'themes', 'round' => $round, 'count' => $count], [$research]);
        if (!$planOnly) {
            foreach ($pending as $option) {
                $this->add($state, ['type' => 'draw', 'key' => $option['key']], [$themes]);
            }
        }
        return $state;
    }

    /** Approves one planned option (key), a planned round, or every planned option and draws them now. */
    private function drawPlanned(array $state, array $data): array
    {
        $targetKey = is_string($data['key'] ?? null) ? $data['key'] : null;
        $targetRound = is_string($data['round'] ?? null) ? $data['round'] : null;
        $approved = [];
        $style = null;
        $picked = [];
        foreach ($state['options'] as $index => $option) {
            if (($option['planOnly'] ?? false) !== true || $option['state'] !== 'planned') {
                continue;
            }
            if ($targetKey !== null && $option['key'] !== $targetKey) {
                continue;
            }
            if ($targetKey === null && $targetRound !== null && $option['round'] !== $targetRound) {
                continue;
            }
            $state['options'][$index]['planOnly'] = false;
            $state['options'][$index]['state'] = 'pending';
            $approved[] = $option['key'];
            $style ??= $option['style'];
            $picked = $option['picked'];
        }
        if ($approved === []) {
            throw new HttpError(404, 'not_found', 'No planned cover ready to draw.');
        }
        $queued = self::active($state) !== [];
        $state['drawing'] = [...($queued ? $state['drawing'] : []), ...$approved];
        $state['error'] = null;
        $state = $this->logCovers($state, 'p' . ++$state['counters']['round'], $approved, $style ?? [], $picked, false);
        foreach ($approved as $key) {
            $this->add($state, ['type' => 'draw', 'key' => $key]);
        }
        return $state;
    }

    /** Replaces one planned option (key) or a planned round with freshly generated theme blueprints. */
    private function replan(array $state, array $data): array
    {
        $targetKey = is_string($data['key'] ?? null) ? $data['key'] : null;
        $targetRound = is_string($data['round'] ?? null) ? $data['round'] : null;
        $keys = [];
        $round = null;
        foreach ($state['options'] as $index => $option) {
            if (($option['planOnly'] ?? false) !== true || !in_array($option['state'], ['planned', 'failed'], true)) {
                continue;
            }
            if ($targetKey !== null && $option['key'] !== $targetKey) {
                continue;
            }
            if ($targetKey === null && $targetRound !== null && $option['round'] !== $targetRound) {
                continue;
            }
            $state = self::rememberRejected($state, $option['theme'] ?? null);
            $state['options'][$index]['theme'] = null;
            $state['options'][$index]['state'] = 'pending';
            $keys[] = $option['key'];
            $round ??= $option['round'];
        }
        if ($keys === [] || $round === null) {
            throw new HttpError(404, 'not_found', 'No planned cover to replan.');
        }
        $state['error'] = null;
        $after = [];
        $activeResearch = self::active($state, 'research')[0]['id'] ?? null;
        if ($activeResearch !== null) {
            $after[] = $activeResearch;
        } elseif ($state['research'] === null) {
            $after[] = $this->add($state, ['type' => 'research']);
        }
        $this->add($state, ['type' => 'themes', 'round' => $round, 'count' => count($keys), 'keys' => $keys], $after);
        return $state;
    }

    /** Removes one or all un-drawn planned options cleanly without cluttering the conversation. */
    private function discardPlanned(array $state, array $data): array
    {
        $targetKey = is_string($data['key'] ?? null) ? $data['key'] : null;
        $targetRound = is_string($data['round'] ?? null) ? $data['round'] : null;
        $kept = [];
        $removed = 0;
        foreach ($state['options'] as $option) {
            $match = ($option['planOnly'] ?? false) === true
                && in_array($option['state'], ['planned', 'failed'], true)
                && ($targetKey === null ? ($targetRound === null || $option['round'] === $targetRound) : $option['key'] === $targetKey);
            if ($match) {
                $state = self::rememberRejected($state, $option['theme'] ?? null);
                $removed++;
                continue;
            }
            $kept[] = $option;
        }
        if ($removed === 0) {
            throw new HttpError(404, 'not_found', 'No planned cover to discard.');
        }
        $state['options'] = $kept;
        return $state;
    }

    /** A message to the AI: what it asks to draw again is drawn as new versions. A message sent while the AI works steers it. */
    private function ask(array $state, array $data): array
    {
        if ($state['chat'] === null) {
            throw new HttpError(409, 'ai_no_conversation', 'The conversation starts with the first covers.');
        }
        [$text, $images] = self::message($data);
        if (self::active($state) !== []) {
            $state = $this->stop($state);
        }
        $key = 'm' . ++$state['counters']['message'];
        $state['chat']['log'][] = ['kind' => 'user', 'key' => $key, 'text' => $text, 'images' => $images];
        $state['chatError'] = null;
        $state['returned'] = null;
        // The choices on the page now, for a cover drawn again from none of the versions.
        $this->add($state, ['type' => 'chat', 'message' => $key, 'style' => self::style(is_array($data['style'] ?? null) ? $data['style'] : []),
            'picked' => self::ids($data['picked'] ?? null, CoverDesign::MAX_REFERENCES)]);
        return $state;
    }

    public function execute(array $item, array $state, callable $ask): array
    {
        $book = ['id' => $state['bookId'], 'metadata' => $state['draft']];
        switch ($item['type']) {
            case 'research':
                // Without the research a cover is still drawn from the book's details.
                $again = ($state['researchAgain'] ?? false) === true && $state['research'] === null;
                return self::lenient(static function () use ($ask, $book, $state, $again): array {
                    $research = $ask('ai/cover-brief', $book + ['uiLanguage' => $state['language']] + ($again ? ['again' => true] : []));
                    return ['brief' => $research['brief'] ?? null, 'summary' => $research['summary'] ?? null] + self::search($research);
                }, ['brief' => null, 'summary' => null]);
            case 'themes':
                $targetKeys = is_array($item['keys'] ?? null) ? $item['keys'] : null;
                $option = $targetKeys !== null ? self::find($state, (string) ($targetKeys[0] ?? '')) : self::first($state, $item['round']);
                if ($option === null) {
                    return ['themes' => null];
                }
                // Unlike the themes of the versions before (and any planned ideas replaced/discarded), with composition so new ones diverge.
                $drawn = is_array($state['rejectedThemes'] ?? null) ? $state['rejectedThemes'] : [];
                foreach ($state['options'] as $other) {
                    $skip = $targetKeys !== null ? in_array($other['key'], $targetKeys, true) : $other['round'] === $item['round'];
                    if (!$skip && is_array($other['theme'] ?? null) && is_string($other['theme']['name'] ?? null)) {
                        $drawn[] = [
                            'name' => $other['theme']['name'],
                            'idea' => is_string($other['theme']['idea'] ?? null) ? $other['theme']['idea'] : '',
                            'composition' => is_string($other['theme']['composition'] ?? null) ? $other['theme']['composition'] : '',
                        ];
                    }
                }
                $drawn = CoverDesign::drawnThemes($drawn);
                return self::lenient(static fn (): array => $ask('ai/cover-themes', self::compact([
                    'books' => [self::compact($book + ['brief' => $state['research']['brief'] ?? null])],
                    'count' => $item['count'],
                    'tags' => $option['style']['tags'],
                    'notes' => $option['style']['notes'],
                    'images' => $option['style']['images'],
                    'references' => $option['picked'] === [] ? null : $option['picked'],
                    'drawn' => $drawn === [] ? null : $drawn,
                    'uiLanguage' => $state['language'],
                ])), ['themes' => null]);
            case 'draw':
                $option = self::find($state, $item['key']);
                if ($option === null) {
                    throw new HttpError(409, 'ai_stopped', 'This cover is no longer asked for.');
                }
                $current = ($option['current'] ?? false) === true;
                return $ask('ai/generate-cover', self::compact($book + [
                    'theme' => $option['theme'],
                    'brief' => $current ? null : ($state['research']['brief'] ?? null),
                    'tags' => $option['style']['tags'],
                    'notes' => $option['style']['notes'],
                    'images' => $option['style']['images'],
                    'ratio' => $option['style']['ratio'] ?? null,
                    'review' => true,
                    'uiLanguage' => $state['language'],
                    'references' => $option['picked'] === [] ? null : $option['picked'],
                    'followReference' => $option['follow'] ? true : null,
                    'changes' => $option['changes'],
                    'current' => $current ? true : null,
                    'scale' => $current ? ($option['style']['scale'] ?? null) : null,
                ]));
            case 'chat':
                $chat = $state['chat'];
                return $ask('ai/cover-chat', self::compact($book + [
                    'brief' => $chat['research']['brief'],
                    'tags' => $chat['context']['tags'],
                    'notes' => $chat['context']['notes'],
                    'references' => $chat['context']['references'] === [] ? null : $chat['context']['references'],
                    'images' => $chat['context']['images'],
                    'uiLanguage' => $state['language'],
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
                if ($current && $failure === null) {
                    $state['research'] = $result;
                }
                if ($current && self::shown($failure)) {
                    foreach (self::roundsOf($state, $item) as $round) {
                        $state = $this->failRound($state, $round, $failure);
                    }
                }
                return $state;
            case 'themes':
                if (!$current || $failure !== null) {
                    return $current && self::shown($failure) ? $this->failRound($state, $item['round'], $failure) : $state;
                }
                return $this->themed($state, $item['round'], is_array($result['themes'] ?? null) ? array_values($result['themes']) : [],
                    is_array($item['keys'] ?? null) ? $item['keys'] : null);
            case 'draw':
                // Drawn, and paid for: shown even when the work was stopped meanwhile.
                $sent = $failure === null ? self::sentOf($result['sent'] ?? null) : null;
                $state = $this->update($state, $item['key'], $failure === null
                    ? self::compact(['state' => 'done', 'candidate' => $result['candidate'] ?? null, 'sent' => $sent])
                    : ['state' => 'failed']);
                if ($current && self::shown($failure)) {
                    $state['error'] = $failure;
                }
                return $state;
            case 'chat':
                // Stopped, or another message came meanwhile: the answer is left, and the message stays.
                if (!$current || $failure !== null && !self::shown($failure)) {
                    return $state;
                }
                if ($failure !== null) {
                    return $this->unsent($state, $item['message'], $failure);
                }
                return $this->answered($state, $item, $result['answer'] ?? []);
        }
        return $state;
    }

    /**
     * The themes the AI chose go to the round's (or replanned subset's) versions.
     * Normal rounds join the conversation and begin drawing; planOnly versions
     * pause in state 'planned' for the reader to approve, swap or discard.
     *
     * @param ?list<string> $targetKeys
     */
    private function themed(array $state, string $round, array $themes, ?array $targetKeys = null): array
    {
        $keys = [];
        $style = null;
        $picked = [];
        $current = false;
        $planOnly = false;
        foreach ($state['options'] as $index => $option) {
            $match = $targetKeys !== null ? in_array($option['key'], $targetKeys, true) : $option['round'] === $round;
            if ($match) {
                $theme = is_array($themes[count($keys)] ?? null) ? $themes[count($keys)] : null;
                $state['options'][$index]['theme'] = $theme;
                if (($option['planOnly'] ?? false) === true) {
                    $planOnly = true;
                    $state['options'][$index]['state'] = $theme !== null ? 'planned' : 'failed';
                }
                $keys[] = $option['key'];
                $style ??= $option['style'];
                $picked = $option['picked'];
                $current = ($option['current'] ?? false) === true;
            }
        }
        if ($planOnly || $targetKeys !== null) {
            return $state;
        }
        return $this->logCovers($state, $round, $keys, $style ?? [], $picked, $current);
    }

    /** Adds a round of covers to the conversation log (initializing the conversation if first). */
    private function logCovers(array $state, string $key, array $keys, array $style, array $picked, bool $current): array
    {
        // The page listed the round newest first; the conversation lists it in order.
        $covers = ['kind' => 'covers', 'key' => $key, 'keys' => $keys];
        if ($state['chat'] === null) {
            $state['chat'] = [
                'research' => $state['research'] ?? ['brief' => null, 'summary' => null],
                'context' => ['tags' => $style['tags'] ?? [], 'notes' => $style['notes'] ?? null, 'references' => $picked, 'images' => $style['images'] ?? null,
                    'current' => $current],
                'log' => [$covers + ['first' => true]],
            ];
        } else {
            $context = $state['chat']['context'];
            $same = self::sameStyle(['tags' => $context['tags'], 'notes' => $context['notes'], 'images' => $context['images']], $style);
            $state['chat']['log'][] = $covers + ['fresh' => true] + ($same ? [] : ['style' => $style]);
        }
        return $state;
    }

    /** The AI's answer to a message, and what it asks to draw again, as new versions. */
    private function answered(array $state, array $item, array $answer): array
    {
        $byNumber = [];
        foreach ($state['options'] as $option) {
            $byNumber[$option['number']] = $option;
        }
        $round = 'r' . ++$state['counters']['round'];
        $given = [];
        foreach ($state['chat']['log'] as $entry) {
            if (($entry['key'] ?? null) === $item['message']) {
                $given = array_column($entry['images'], 'id');
            }
        }
        $redrawn = [];
        foreach (is_array($answer['redraw'] ?? null) ? array_values($answer['redraw']) : [] as $index => $entry) {
            $base = is_int($entry['from'] ?? null) ? ($byNumber[$entry['from']] ?? null) : null;
            // From the book's current cover when the AI says so, or when the version it comes from was.
            $current = ($entry['current'] ?? false) === true || ($base['current'] ?? false) === true;
            $option = $base !== null
                ? self::option($round . '-' . $index, ++$state['counters']['number'], $round, $base['picked'], $base['follow'], self::withImages($base['style'], $given), $current)
                : self::option($round . '-' . $index, ++$state['counters']['number'], $round, $item['picked'], false, self::withImages($item['style'], $given), $current);
            $from = $base !== null ? $base['number'] : 0;
            // Drawn again from the start: what to keep and what to change are its direction, not a theme.
            $redrawn[] = ['from' => $from, 'label' => is_string($entry['label'] ?? null) ? $entry['label'] : null, 'changes' => ['from' => $from] + $entry] + $option;
        }
        $reply = ['kind' => 'assistant', 'key' => 'm' . ++$state['counters']['message'], 'text' => (string) ($answer['reply'] ?? ''), 'redraw' => $answer['redraw'] ?? []]
            + (is_array($answer['preset'] ?? null) ? ['preset' => $answer['preset']] : []) + self::search($answer);
        $state['chat']['log'][] = $reply;
        if ($redrawn === []) {
            return $state;
        }
        $state['chat']['log'][] = ['kind' => 'covers', 'key' => $round, 'keys' => array_column($redrawn, 'key'), 'after' => true];
        $state['error'] = null;
        $state['options'] = [...$redrawn, ...$state['options']];
        // Covers asked for while the AI answered are still in line: these join them.
        $state['drawing'] = [...(self::active($state) !== [] ? $state['drawing'] : []), ...array_column($redrawn, 'key')];
        foreach ($redrawn as $option) {
            $this->add($state, ['type' => 'draw', 'key' => $option['key']]);
        }
        return $state;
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

    /** The versions of a round are not drawn: why is shown. */
    private function failRound(array $state, ?string $round, array $failure): array
    {
        $state['error'] = $failure;
        foreach ($state['options'] as $index => $option) {
            if ($option['round'] === $round && $option['state'] === 'pending') {
                $state['options'][$index]['state'] = 'failed';
            }
        }
        return $state;
    }

    /**
     * The conversation as the route reads it, up to the message being
     * answered: the same each time for what was said before, so it comes
     * from OpenAI's cache (the page's sent).
     */
    private function sent(array $state, string $message): array
    {
        $byKey = array_column($state['options'], null, 'key');
        $log = [];
        foreach ($state['chat']['log'] as $entry) {
            if ($entry['kind'] === 'user') {
                $log[] = self::compact(['kind' => 'user', 'text' => $entry['text'], 'images' => $entry['images'] === [] ? null : array_column($entry['images'], 'id')]);
                if ($entry['key'] === $message) {
                    break;
                }
            } elseif ($entry['kind'] === 'assistant') {
                $log[] = ['kind' => 'assistant', 'text' => $entry['text'], 'redraw' => $entry['redraw']]
                    + (is_array($entry['preset'] ?? null) ? ['preset' => $entry['preset']] : []);
            } else {
                $covers = [];
                foreach ($entry['keys'] as $key) {
                    $option = $byKey[$key] ?? null;
                    if ($option === null || $option['state'] !== 'done' || !is_array($option['candidate'])) {
                        continue;
                    }
                    $review = $option['candidate']['review'] ?? null;
                    $covers[] = self::compact([
                        'number' => $option['number'],
                        'from' => $option['from'] ?: null,
                        'label' => ($option['label'] ?? null) ?: ($option['theme']['name'] ?? null) ?: (($option['current'] ?? false) === true ? 'redrawn from the book\'s current cover' : null),
                        'history' => $option['candidate']['history'] ?? null,
                        'review' => is_array($review) ? ['verdict' => $review['verdict'] ?? null, 'note' => $review['note'] ?? null] : null,
                    ]);
                }
                if ($covers !== []) {
                    $log[] = ['kind' => 'covers', 'covers' => $covers] + self::compact($entry['style'] ?? []);
                }
            }
        }
        return self::lastEntries($log);
    }

    /** The version used as the book's cover: the page shows it as applied, and does not offer it again. */
    public function markApplied(array $state, array $data): array
    {
        $candidate = $data['candidate'] ?? null;
        foreach ($state['options'] as $option) {
            if (is_string($candidate) && $option['state'] === 'done' && ($option['candidate']['id'] ?? null) === $candidate) {
                $state['applied'] = [$state['bookId'] => $candidate];
                return $state;
            }
        }
        throw new HttpError(400, 'invalid_field', 'candidate must be a version of this conversation.', ['field' => 'candidate']);
    }

    public function view(array $state): array
    {
        // A version being drawn says so, apart from the ones that wait in line; the prompt stays on the server until asked for.
        $drawing = array_column(array_filter(self::active($state, 'draw'), static fn (array $item): bool => $item['state'] === 'running'), 'key');
        return [
            'bookId' => $state['bookId'],
            'options' => array_map(static function (array $option) use ($drawing): array {
                if ($option['state'] === 'pending' && in_array($option['key'], $drawing, true)) {
                    $option = ['state' => 'running'] + $option;
                }
                return isset($option['sent']) ? ['sent' => true] + $option : $option;
            }, $state['options']),
            'applied' => $state['applied'][$state['bookId']] ?? null,
            'chat' => $state['chat'],
            'drawing' => $state['drawing'],
            'busy' => $this->busy($state),
            'error' => $state['error'],
            'chatError' => $state['chatError'],
            'returned' => $state['returned'],
        ];
    }

    /** What drew one cover version, for the person to read: null when drawn before it was kept or not done. */
    public function promptOf(array $state, string $optionKey): ?array
    {
        $option = self::find($state, $optionKey);
        return $option !== null && ($option['state'] ?? null) === 'done' && is_array($option['sent'] ?? null) ? $option['sent'] : null;
    }

    /** Art-direction source of one drawn cover version, for distilling a reusable style preset. */
    public function presetSourceOf(array $state, string $optionKey): ?array
    {
        $option = self::find($state, $optionKey);
        if ($option === null || ($option['state'] ?? null) !== 'done') {
            return null;
        }
        return [
            'bookId' => $state['bookId'],
            'tags' => $option['style']['tags'] ?? [],
            'notes' => $option['style']['notes'] ?? null,
            'changes' => $option['changes'] ?? null,
            'theme' => $option['theme'] ?? null,
            'history' => is_string($option['candidate']['history'] ?? null) ? $option['candidate']['history'] : null,
            'candidateId' => is_string($option['candidate']['id'] ?? null) ? $option['candidate']['id'] : null,
        ];
    }

    /**
     * What drew a cover, as the image model got it: the prompt word for word,
     * and how many images of each kind went with it.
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

    /** Keeps a replaced or discarded planned theme in history so future themes avoid repeating it. */
    private static function rememberRejected(array $state, mixed $theme): array
    {
        if (!is_array($theme) || !is_string($theme['name'] ?? null) || trim($theme['name']) === '') {
            return $state;
        }
        $list = is_array($state['rejectedThemes'] ?? null) ? $state['rejectedThemes'] : [];
        $list[] = [
            'name' => $theme['name'],
            'idea' => is_string($theme['idea'] ?? null) ? $theme['idea'] : '',
            'composition' => is_string($theme['composition'] ?? null) ? $theme['composition'] : '',
        ];
        $state['rejectedThemes'] = CoverDesign::drawnThemes($list);
        return $state;
    }

    protected function busy(array $state): mixed
    {
        $active = self::active($state);
        $types = array_column($active, 'type');
        // Covers being drawn are what is shown while the ones asked for after them wait or have their themes chosen.
        $drawing = array_filter($active, static fn (array $item): bool => $item['type'] === 'draw' && $item['state'] === 'running') !== [];
        foreach (['chat' => 'chat', 'research' => 'brief', 'themes' => 'themes', 'draw' => 'generate'] as $type => $busy) {
            if ($drawing && $type !== 'chat') {
                return 'generate';
            }
            if (in_array($type, $types, true)) {
                return $busy;
            }
        }
        return null;
    }

    protected function progress(array $state): array
    {
        $busy = $this->busy($state);
        if ($busy !== 'generate') {
            return ['what' => $busy ?? 'drawing'];
        }
        $done = 0;
        foreach ($state['options'] as $option) {
            if (in_array($option['key'], $state['drawing'], true) && in_array($option['state'], ['done', 'failed'], true)) {
                $done++;
            }
        }
        return ['what' => 'drawing', 'done' => $done, 'total' => count($state['drawing'])];
    }

    protected function summary(array $state): array
    {
        $covers = [];
        foreach ($state['options'] as $option) {
            if ($option['state'] === 'done' && is_string($option['candidate']['history'] ?? null) && count($covers) < 3) {
                $covers[] = $option['candidate']['history'];
            }
        }
        $last = $state['chat'] === null ? null : end($state['chat']['log']);
        $said = match ($last['kind'] ?? null) {
            'user' => ['who' => 'me', 'text' => mb_substr($last['text'], 0, 200)],
            'assistant' => ['who' => 'ai', 'text' => mb_substr($last['text'], 0, 200)],
            'covers' => ['who' => 'ai', 'drawn' => count(array_filter($state['options'], static fn (array $option): bool => in_array($option['key'], $last['keys'], true) && $option['state'] === 'done'))],
            default => [],
        };
        return $said + ['covers' => $covers, 'failed' => $state['error'] !== null || $state['chatError'] !== null];
    }

    /** A version to draw; current: redrawn from the book's current cover; planOnly: pause after themes for approval. */
    private static function option(string $key, int $number, string $round, array $picked, bool $follow, array $style, bool $current = false, bool $planOnly = false): array
    {
        return [
            'key' => $key, 'number' => $number, 'round' => $round, 'theme' => null, 'state' => 'pending', 'candidate' => null,
            'references' => $picked !== [], 'picked' => $picked, 'follow' => $follow && !$current, 'style' => $style,
            'from' => 0, 'label' => null, 'changes' => null, 'current' => $current, 'planOnly' => $planOnly && !$current,
        ];
    }

    private static function find(array $state, string $key): ?array
    {
        foreach ($state['options'] as $option) {
            if ($option['key'] === $key) {
                return $option;
            }
        }
        return null;
    }

    private static function first(array $state, string $round): ?array
    {
        foreach ($state['options'] as $option) {
            if ($option['round'] === $round) {
                return $option;
            }
        }
        return null;
    }

    /**
     * The rounds an item of research was asked for: those whose themes come
     * after it, one, or more when covers were asked for while it was done.
     *
     * @return list<string>
     */
    private static function roundsOf(array $state, array $item): array
    {
        $rounds = [];
        foreach ($state['work'] as $other) {
            if (in_array($item['id'], $other['after'], true) && isset($other['round'])) {
                $rounds[] = $other['round'];
            }
        }
        return $rounds;
    }

    private function update(array $state, string $key, array $change): array
    {
        foreach ($state['options'] as $index => $option) {
            if ($option['key'] === $key) {
                $state['options'][$index] = $change + $option;
            }
        }
        return $state;
    }

    /** The style choices of a round, as each of its covers is drawn with them. */
    private static function sameStyle(array $a, array $b): bool
    {
        return [$a['tags'] ?? [], $a['notes'] ?? '', $a['images'] ?? []] === [$b['tags'] ?? [], $b['notes'] ?? '', $b['images'] ?? []];
    }
}

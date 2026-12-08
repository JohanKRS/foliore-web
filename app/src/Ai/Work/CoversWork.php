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
     * is free.
     */
    private function generate(array $state, array $data): array
    {
        $style = self::style($data);
        $picked = self::ids($data['picked'] ?? null, CoverDesign::MAX_REFERENCES);
        $current = ($data['current'] ?? false) === true;
        $follow = ($data['follow'] ?? false) === true && $picked === [] && !$current;
        $count = self::count($data['versions'] ?? null, CoverDesign::MAX_VERSIONS);
        $round = 'r' . ++$state['counters']['round'];
        $pending = [];
        for ($index = 0; $index < $count; $index++) {
            $pending[] = self::option($round . '-' . $index, ++$state['counters']['number'], $round, $picked, $follow, $style, $current);
        }
        $queued = self::active($state) !== [];
        $state['options'] = [...$pending, ...$state['options']];
        $state['drawing'] = [...($queued ? $state['drawing'] : []), ...array_column($pending, 'key')];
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
        foreach ($pending as $option) {
            $this->add($state, ['type' => 'draw', 'key' => $option['key']], [$themes]);
        }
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
                    return ['brief' => $research['brief'] ?? null, 'summary' => $research['summary'] ?? null];
                }, ['brief' => null, 'summary' => null]);
            case 'themes':
                $option = self::first($state, $item['round']);
                if ($option === null) {
                    return ['themes' => null];
                }
                // Unlike the themes of the versions before, also those of a round chosen while this one waited in line.
                // With what each was about, not only its name, for the new ones to take other subjects.
                $drawn = [];
                foreach ($state['options'] as $other) {
                    if ($other['round'] !== $item['round'] && is_array($other['theme'] ?? null) && is_string($other['theme']['name'] ?? null)) {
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
                return $this->themed($state, $item['round'], is_array($result['themes'] ?? null) ? array_values($result['themes']) : []);
            case 'draw':
                // Drawn, and paid for: shown even when the work was stopped meanwhile.
                $state = $this->update($state, $item['key'], $failure === null
                    ? ['state' => 'done', 'candidate' => $result['candidate'] ?? null]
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

    /** The themes the AI chose go to the round's versions, which the conversation shows, and the drawing begins. */
    private function themed(array $state, string $round, array $themes): array
    {
        $keys = [];
        $style = null;
        $picked = [];
        $current = false;
        foreach ($state['options'] as $index => $option) {
            if ($option['round'] === $round) {
                $state['options'][$index]['theme'] = is_array($themes[count($keys)] ?? null) ? $themes[count($keys)] : null;
                $keys[] = $option['key'];
                $style ??= $option['style'];
                $picked = $option['picked'];
                $current = ($option['current'] ?? false) === true;
            }
        }
        // The page listed the round newest first; the conversation lists it in order.
        $covers = ['kind' => 'covers', 'key' => $round, 'keys' => $keys];
        if ($state['chat'] === null) {
            $state['chat'] = [
                'research' => $state['research'] ?? ['brief' => null, 'summary' => null],
                'context' => ['tags' => $style['tags'] ?? [], 'notes' => $style['notes'] ?? null, 'references' => $picked, 'images' => $style['images'] ?? null,
                    'current' => $current],
                'log' => [$covers + ['first' => true]],
            ];
        } else {
            $context = $state['chat']['context'];
            $same = self::sameStyle(['tags' => $context['tags'], 'notes' => $context['notes'], 'images' => $context['images']], $style ?? []);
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
        $reply = ['kind' => 'assistant', 'key' => 'm' . ++$state['counters']['message'], 'text' => (string) ($answer['reply'] ?? ''), 'redraw' => $answer['redraw'] ?? []];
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
                $log[] = ['kind' => 'assistant', 'text' => $entry['text'], 'redraw' => $entry['redraw']];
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
        // A version being drawn says so, apart from the ones that wait in line.
        $drawing = array_column(array_filter(self::active($state, 'draw'), static fn (array $item): bool => $item['state'] === 'running'), 'key');
        return [
            'bookId' => $state['bookId'],
            'options' => array_map(static fn (array $option): array => $option['state'] === 'pending' && in_array($option['key'], $drawing, true)
                ? ['state' => 'running'] + $option : $option, $state['options']),
            'applied' => $state['applied'][$state['bookId']] ?? null,
            'chat' => $state['chat'],
            'drawing' => $state['drawing'],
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

    /** A version to draw; current: redrawn from the book's current cover. */
    private static function option(string $key, int $number, string $round, array $picked, bool $follow, array $style, bool $current = false): array
    {
        return [
            'key' => $key, 'number' => $number, 'round' => $round, 'theme' => null, 'state' => 'pending', 'candidate' => null,
            'references' => $picked !== [], 'picked' => $picked, 'follow' => $follow && !$current, 'style' => $style,
            'from' => 0, 'label' => null, 'changes' => null, 'current' => $current,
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

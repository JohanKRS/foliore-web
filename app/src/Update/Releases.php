<?php

declare(strict_types=1);

namespace Foliore\Update;

use Foliore\Storage\Settings;

/**
 * The repository's releases, kept in the main database's settings so the
 * page shows them without asking GitHub again. The list is asked when an
 * administrator says so, and once a day when the daily check is on.
 *
 * It comes from releases.json, which each release carries (the release
 * workflow writes it with tools/releases-json.php): the address
 * releases/latest/download/releases.json is an ordinary download, with no
 * limit. GitHub's API answers a server without a token only 60 times an hour,
 * a limit a shared host shares with every other site on its address, so it is
 * asked only when the latest release has no such file (a release made before
 * it, or by hand) or the file can't be read.
 *
 * A release here: version, publishedAt, url, notes (the CHANGELOG's section,
 * in Markdown), php (the oldest PHP it runs on), and server and docker, its
 * two ZIPs ({name, url, size, sha256}; sha256 is null when GitHub gave none).
 */
final class Releases
{
    public const REPOSITORY = 'JohanKRS/foliore-web';
    public const AUTO_KEY = 'updates.autoCheck';
    /** The release's own list of releases, an asset of every release since it was added. */
    public const MANIFEST = 'releases.json';
    public const MANIFEST_FORMAT = 1;
    private const LIST_KEY = 'updates.releases';
    private const CHECKED_KEY = 'updates.checkedAt';
    private const TRIED_KEY = 'updates.triedAt';
    private const DAY = 86400;
    private const MAX_RELEASES = 100;
    private const MAX_NOTES = 20000;
    /** A release's own line in its notes: <!-- foliore-web: php>=8.1 -->. */
    private const REQUIREMENTS = '/<!--\s*foliore-web:\s*php>=(\d+\.\d+(?:\.\d+)?)\s*-->/';

    public function __construct(
        private readonly Settings $settings,
        private readonly GitHub $github,
        private readonly string $repository = self::REPOSITORY,
    ) {
    }

    /** @return list<array<string, mixed>> newest first */
    public function list(): array
    {
        $list = json_decode((string) $this->settings->get(self::LIST_KEY, '[]'), true);
        return is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
    }

    public function checkedAt(): ?int
    {
        $at = $this->settings->get(self::CHECKED_KEY);
        return $at === null ? null : (int) $at;
    }

    public function autoCheck(): bool
    {
        return $this->settings->get(self::AUTO_KEY, '1') === '1';
    }

    public function setAutoCheck(bool $on): void
    {
        $this->settings->set(self::AUTO_KEY, $on ? '1' : '0');
    }

    /** The daily check is on, the last one was more than a day ago, and no daily check failed in the last hour. */
    public function due(int $now): bool
    {
        return $this->autoCheck() && ($this->checkedAt() ?? 0) <= $now - self::DAY
            && (int) $this->settings->get(self::TRIED_KEY, '0') <= $now - 3600;
    }

    /** A daily check failed (GitHub unreachable or busy): the next one waits an hour. */
    public function tried(int $now): void
    {
        $this->settings->set(self::TRIED_KEY, (string) $now);
    }

    /** @return array<string, mixed>|null */
    public function find(string $version): ?array
    {
        foreach ($this->list() as $release) {
            if ($release['version'] === $version) {
                return $release;
            }
        }
        return null;
    }

    /** @return array<string, mixed>|null the newest release newer than $version that can be installed */
    public function newest(string $version): ?array
    {
        foreach ($this->list() as $release) {
            if (self::newer($release['version'], $version) && $release['server'] !== null) {
                return $release;
            }
        }
        return null;
    }

    public static function newer(string $candidate, string $than): bool
    {
        return version_compare($candidate, $than, '>');
    }

    /**
     * Asks GitHub for the list again and keeps it: the latest release's
     * releases.json, or GitHub's API when that can't be had.
     *
     * @return list<array<string, mixed>>
     */
    public function refresh(int $now): array
    {
        $list = $this->fromManifest() ?? $this->fromApi($now);
        $this->settings->set(self::LIST_KEY, json_encode($list, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $this->settings->set(self::CHECKED_KEY, (string) $now);
        return $list;
    }

    public function manifestUrl(): string
    {
        return 'https://github.com/' . $this->repository . '/releases/latest/download/' . self::MANIFEST;
    }

    /**
     * The latest release's releases.json, read as GitHub's API would list the
     * same releases. Null, to ask the API instead, when it is missing, can't
     * be fetched or read, or lists no release that can be shown.
     *
     * @return list<array<string, mixed>>|null
     */
    private function fromManifest(): ?array
    {
        try {
            $answer = $this->github->get($this->manifestUrl(), 4 * 1024 * 1024, 15);
        } catch (UpdateError $error) {
            error_log('[Foliore] ' . self::MANIFEST . ' could not be read, so GitHub\'s API is asked: ' . $error->getMessage());
            return null;
        }
        if ($answer['status'] !== 200) {
            if ($answer['status'] !== 404) {
                error_log('[Foliore] GitHub answered ' . $answer['status'] . ' for ' . self::MANIFEST . ', so its API is asked.');
            }
            return null;
        }
        $json = json_decode($answer['body'], true);
        if (!is_array($json) || ($json['format'] ?? null) !== self::MANIFEST_FORMAT || !is_array($json['releases'] ?? null)
            || !array_is_list($json['releases'])) {
            error_log('[Foliore] ' . self::MANIFEST . ' is not a list of releases this version reads, so GitHub\'s API is asked.');
            return null;
        }
        $list = self::parse($json['releases']);
        return $list === [] ? null : $list;
    }

    /**
     * GitHub's API, as the updater asked before releases.json.
     *
     * @return list<array<string, mixed>>
     */
    private function fromApi(int $now): array
    {
        $answer = $this->github->get('https://api.github.com/repos/' . $this->repository . '/releases?per_page=' . self::MAX_RELEASES, 8 * 1024 * 1024);
        if (in_array($answer['status'], [403, 429], true) && (($answer['headers']['x-ratelimit-remaining'] ?? '') === '0' || $answer['status'] === 429)) {
            $reset = (int) ($answer['headers']['x-ratelimit-reset'] ?? 0);
            throw new UpdateError('github_rate_limited', 'GitHub asks this server to wait before asking again.', ['retryAt' => $reset > 0 ? $reset : $now + 3600], 503);
        }
        if ($answer['status'] !== 200) {
            throw new UpdateError('github_unreachable', 'GitHub answered ' . $answer['status'] . '.', [], 502);
        }
        $json = json_decode($answer['body'], true);
        if (!is_array($json) || !array_is_list($json)) {
            throw new UpdateError('github_unreachable', 'GitHub\'s answer was not a list of releases.', [], 502);
        }
        return self::parse($json);
    }

    /**
     * GitHub's releases, as kept here: published versions only (no drafts,
     * pre-releases or other tags), newest first. releases.json lists them in
     * the API's own shape, with only the fields read here, and goes through
     * the same checks (addresses on GitHub only, a digest that is a SHA-256).
     *
     * @param list<mixed> $releases
     * @return list<array<string, mixed>>
     */
    public static function parse(array $releases): array
    {
        $list = [];
        foreach ($releases as $release) {
            if (!is_array($release) || ($release['draft'] ?? false) || ($release['prerelease'] ?? false)) {
                continue;
            }
            if (preg_match('/^v(\d{1,4}\.\d{1,4}\.\d{1,4})$/', (string) ($release['tag_name'] ?? ''), $match) !== 1) {
                continue;
            }
            $version = $match[1];
            $assets = [];
            foreach (is_array($release['assets'] ?? null) ? $release['assets'] : [] as $asset) {
                if (is_array($asset) && is_string($asset['name'] ?? null)) {
                    $assets[$asset['name']] = $asset;
                }
            }
            $body = is_string($release['body'] ?? null) ? $release['body'] : '';
            $php = preg_match(self::REQUIREMENTS, $body, $requirement) === 1 ? $requirement[1] : '8.1';
            $notes = trim((string) preg_replace('/<!--.*?-->/s', '', str_replace("\r\n", "\n", $body)));
            $list[] = [
                'version' => $version,
                'publishedAt' => is_string($release['published_at'] ?? null) ? $release['published_at'] : null,
                'url' => self::safeUrl($release['html_url'] ?? null, 'https://github.com/'),
                'notes' => mb_substr($notes, 0, self::MAX_NOTES),
                'php' => $php,
                'server' => self::asset($assets, "foliore-web-$version.zip"),
                'docker' => self::asset($assets, "foliore-web-docker-$version.zip"),
            ];
        }
        usort($list, static fn (array $a, array $b): int => version_compare($b['version'], $a['version']));
        return array_slice($list, 0, self::MAX_RELEASES);
    }

    /**
     * @param array<string, array<string, mixed>> $assets
     * @return array{name: string, url: string, size: int, sha256: ?string, sha256Url: ?string}|null
     */
    private static function asset(array $assets, string $name): ?array
    {
        $asset = $assets[$name] ?? null;
        $url = self::safeUrl($asset['browser_download_url'] ?? null, 'https://github.com/');
        if ($asset === null || $url === null) {
            return null;
        }
        $digest = is_string($asset['digest'] ?? null) && preg_match('/^sha256:([a-f0-9]{64})$/', $asset['digest'], $match) === 1 ? $match[1] : null;
        return [
            'name' => $name,
            'url' => $url,
            'size' => (int) ($asset['size'] ?? 0),
            'sha256' => $digest,
            'sha256Url' => self::safeUrl($assets["$name.sha256"]['browser_download_url'] ?? null, 'https://github.com/'),
        ];
    }

    private static function safeUrl(mixed $url, string $prefix): ?string
    {
        return is_string($url) && str_starts_with($url, $prefix) && GitHub::allowed($url) ? $url : null;
    }
}

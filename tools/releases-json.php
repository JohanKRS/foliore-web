<?php

/*
 * Writes releases.json, the list of releases that Settings › Updates reads
 * from releases/latest/download/releases.json instead of GitHub's API (which
 * answers a server without a token 60 times an hour, a limit a shared host
 * shares with every site on its address). The release workflow puts it on
 * every release, so the latest one always has it.
 *
 * The releases are listed in the API's own shape, with only the fields
 * Foliore\Update\Releases::parse reads: the published releases GitHub lists
 * now, and the one being made, from the files tools/build-release.sh left in
 * dist/ (its notes and its ZIPs, with their SHA-256).
 *
 *   gh api "repos/JohanKRS/foliore-web/releases?per_page=100" --paginate --slurp > dist/github-releases.json
 *   php tools/releases-json.php dist/github-releases.json 0.36.0 dist JohanKRS/foliore-web
 */

declare(strict_types=1);

const FORMAT = 1;
const MAX_RELEASES = 100;
const TAG = '/^v\d{1,4}\.\d{1,4}\.\d{1,4}$/';

[, $listed, $version, $dist, $repository] = $argv + [null, null, null, null, null];
if (!is_string($listed) || !is_file($listed) || !is_string($version) || preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}$/', $version) !== 1
    || !is_string($dist) || !is_dir($dist) || !is_string($repository) || preg_match('#^[\w.-]+/[\w.-]+$#', $repository) !== 1) {
    fwrite(STDERR, "Usage: php tools/releases-json.php <github-releases.json> <version> <dist> <owner/repository>\n");
    exit(1);
}
$dist = rtrim($dist, '/');

$pages = json_decode((string) file_get_contents($listed), true);
if (!is_array($pages) || !array_is_list($pages)) {
    fwrite(STDERR, "$listed is not GitHub's list of releases\n");
    exit(1);
}
// gh api --paginate --slurp gives a list of pages; a single answer is the list itself.
$releases = $pages !== [] && is_array($pages[0]) && array_is_list($pages[0]) ? array_merge(...$pages) : $pages;

$tag = "v$version";
$list = [];
foreach ($releases as $release) {
    if (!is_array($release) || ($release['draft'] ?? true) || ($release['prerelease'] ?? true)
        || preg_match(TAG, (string) ($release['tag_name'] ?? '')) !== 1 || $release['tag_name'] === $tag) {
        continue;
    }
    $list[] = entry($release);
}

$notes = (string) @file_get_contents("$dist/notes.md");
if (trim($notes) === '') {
    fwrite(STDERR, "$dist/notes.md is missing or empty: run tools/build-release.sh first\n");
    exit(1);
}
$assets = [];
foreach (["foliore-web-$version.zip", "foliore-web-docker-$version.zip"] as $zip) {
    foreach ([$zip, "$zip.sha256"] as $name) {
        if (!is_file("$dist/$name")) {
            fwrite(STDERR, "$dist/$name is missing: run tools/build-release.sh first\n");
            exit(1);
        }
        $assets[] = [
            'name' => $name,
            'size' => filesize("$dist/$name"),
            'digest' => 'sha256:' . hash_file('sha256', "$dist/$name"),
            'browser_download_url' => "https://github.com/$repository/releases/download/$tag/$name",
        ];
    }
}
$list[] = [
    'tag_name' => $tag,
    'draft' => false,
    'prerelease' => false,
    'published_at' => gmdate('Y-m-d\TH:i:s\Z'),
    'html_url' => "https://github.com/$repository/releases/tag/$tag",
    'body' => $notes,
    'assets' => $assets,
];

usort($list, static fn (array $a, array $b): int => version_compare(substr($b['tag_name'], 1), substr($a['tag_name'], 1)));
$manifest = ['format' => FORMAT, 'repository' => $repository, 'releases' => array_slice($list, 0, MAX_RELEASES)];
file_put_contents("$dist/releases.json", json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
echo 'Wrote ' . count($manifest['releases']) . " releases to $dist/releases.json\n";

/**
 * A release as the API lists it, with only what the updater reads.
 *
 * @param array<string, mixed> $release
 * @return array<string, mixed>
 */
function entry(array $release): array
{
    $assets = [];
    foreach (is_array($release['assets'] ?? null) ? $release['assets'] : [] as $asset) {
        if (is_array($asset) && is_string($asset['name'] ?? null) && preg_match('/\.zip(\.sha256)?$/', $asset['name']) === 1) {
            $assets[] = [
                'name' => $asset['name'],
                'size' => (int) ($asset['size'] ?? 0),
                'digest' => is_string($asset['digest'] ?? null) ? $asset['digest'] : null,
                'browser_download_url' => $asset['browser_download_url'] ?? null,
            ];
        }
    }
    return [
        'tag_name' => $release['tag_name'],
        'draft' => false,
        'prerelease' => false,
        'published_at' => $release['published_at'] ?? null,
        'html_url' => $release['html_url'] ?? null,
        'body' => is_string($release['body'] ?? null) ? $release['body'] : '',
        'assets' => $assets,
    ];
}

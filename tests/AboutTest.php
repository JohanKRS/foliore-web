<?php

declare(strict_types=1);

namespace Foliore\Tests;

/**
 * The About section reads its licence texts and the privacy notice from
 * files that come with Foliore Web; each one it names must be there.
 */
final class AboutTest extends TestCase
{
    public function testEveryNoticeAndPolicyFileExists(): void
    {
        $root = dirname(__DIR__);
        $source = (string) file_get_contents($root . '/assets/js/views/about.js');
        preg_match_all("~path: '([^']+)'~", $source, $paths);
        preg_match_all("~'(assets/legal/[^']+)'~", $source, $policies);
        $files = array_unique([...$paths[1], ...$policies[1]]);
        $this->assertTrue(count($files) >= 9, 'found the notices: ' . implode(', ', $files));
        foreach ($files as $path) {
            $this->assertTrue(is_file($root . '/' . $path) && filesize($root . '/' . $path) > 200, "$path is missing or empty");
        }
    }
}

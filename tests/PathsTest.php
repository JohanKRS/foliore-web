<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Paths;

final class PathsTest extends TestCase
{
    public function testNormalizeResolvesDots(): void
    {
        $this->assertSame('/srv/www/data', Paths::normalize('/srv/www/./site/../data/'));
        $this->assertSame('/srv/foliore-data', Paths::normalize('/srv/www/../foliore-data'));
        $this->assertSame('C:/sites/data', Paths::normalize('C:\\sites\\foliore\\..\\data'));
        $this->assertSame('data/books', Paths::normalize('data//books/'));
    }

    public function testIsAbsolute(): void
    {
        $this->assertTrue(Paths::isAbsolute('/srv/data'));
        $this->assertTrue(Paths::isAbsolute('C:\\data'));
        $this->assertFalse(Paths::isAbsolute('data'));
        $this->assertFalse(Paths::isAbsolute('../data'));
    }

    public function testIsInsideDoesNotMatchSiblingPrefixes(): void
    {
        $this->assertTrue(Paths::isInside('/srv/www/data', '/srv/www'));
        $this->assertTrue(Paths::isInside('/srv/www', '/srv/www'));
        $this->assertFalse(Paths::isInside('/srv/www-data', '/srv/www'));
        $this->assertFalse(Paths::isInside('/srv/www/../data', '/srv/www'));
    }

    public function testWriteAtomicReplacesWholeFile(): void
    {
        $dir = $this->temporaryDir();
        Paths::writeAtomic("$dir/file.txt", 'first');
        Paths::writeAtomic("$dir/file.txt", 'second');
        $this->assertSame('second', file_get_contents("$dir/file.txt"));
        $this->assertSame(['.', '..', 'file.txt'], scandir($dir));
    }
}

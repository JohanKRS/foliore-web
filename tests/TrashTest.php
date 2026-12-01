<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Library\Trash;

/** The Trash's times (docs/trash.md); LibraryApiTest moves books in and out of it. */
final class TrashTest extends TestCase
{
    public function testTimestamps(): void
    {
        $this->assertSame(1_800_000_000_000, Trash::millis('2027-01-15T08:00:00Z'));
        $this->assertSame(1_800_000_000_123, Trash::millis('2027-01-15T08:00:00.123456789Z'));
        $this->assertSame(1_800_000_000_500, Trash::millis('2027-01-15T08:00:00.5Z'));
        $this->assertSame(1_800_000_000_000, Trash::millis('2027-01-15T05:00:00-03:00'));
        $this->assertSame(1_800_000_000_000 - 60_000 * 8 * 60, Trash::millis('2027-01-15T00:00Z'));
        foreach (['', 'now', '2027-01-15', '2027-02-30T00:00:00Z', '2027-01-15T24:00:00Z', '2027-01-15 08:00:00Z', '2027-01-15T08:00:00z',
            '2027-01-15T08:00:00+19:00', '2027-01-15T08:00:00.1234567890Z'] as $invalid) {
            $this->assertSame(null, Trash::millis($invalid), $invalid);
        }
        // Instants first, then text: \"03.5Z\" is later than \"03Z\" although it sorts first as text.
        $this->assertSame(-1, Trash::compare('2027-01-15T08:00:03Z', '2027-01-15T08:00:03.5Z'));
        $this->assertSame(1, Trash::compare('2027-01-15T08:00:03Z', '2027-01-15T08:00:03.000Z'), 'same instant: then as text');
        $this->assertFalse(Trash::expired('not a time', 1_800_000_000), 'an unreadable time never deletes a book');
        $this->assertTrue(Trash::expired('2027-01-15T08:00:00Z', 1_800_000_000 + Trash::RETENTION_SECONDS));
        $this->assertFalse(Trash::expired('2027-01-15T08:00:00Z', 1_800_000_000 + Trash::RETENTION_SECONDS - 1));
    }
}

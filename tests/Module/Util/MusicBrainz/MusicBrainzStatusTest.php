<?php

declare(strict_types=1);

/**
 * vim:set softtabstop=4 shiftwidth=4 expandtab:
 *
 * LICENSE: GNU Affero General Public License, version 3 (AGPL-3.0-or-later)
 * Copyright Ampache.org, 2001-2026
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 */

namespace Ampache\Module\Util\MusicBrainz;

use PHPUnit\Framework\TestCase;

class MusicBrainzStatusTest extends TestCase
{
    public function testASuccessStartsTheRowAgainButKeepsTheTotal(): void
    {
        $subject = new MusicBrainzStatus();
        for ($count = 0; $count < 4; $count++) {
            $subject->recordFailure();
        }
        $subject->recordSuccess();
        $subject->recordFailure();

        self::assertFalse($subject->isDown());
        self::assertSame(5, $subject->getFailures());
    }

    public function testItIsDownAfterFiveFailuresInARow(): void
    {
        $subject = new MusicBrainzStatus();
        for ($count = 0; $count < 4; $count++) {
            $subject->recordFailure();
        }
        self::assertFalse($subject->isDown());

        $subject->recordFailure();
        self::assertTrue($subject->isDown());
        self::assertSame(5, $subject->getFailures());
    }

    public function testItIsTriedAgainAfterAMinute(): void
    {
        $now     = 1000;
        $subject = new MusicBrainzStatus(static function () use (&$now): int {
            return $now;
        });
        for ($count = 0; $count < 5; $count++) {
            $subject->recordFailure();
        }

        $now = 1059;
        $subject->recordSkippedLookup();
        self::assertTrue($subject->isDown());

        // a skipped lookup says nothing about the server, so it does not start the minute again.
        $now = 1060;
        self::assertFalse($subject->isDown());

        $subject->recordFailure();
        self::assertTrue($subject->isDown());

        $now = 1120;
        $subject->recordSuccess();
        $subject->recordFailure();
        self::assertFalse($subject->isDown());
        self::assertSame(8, $subject->getFailures());
    }

    public function testSkippedFilesAreCounted(): void
    {
        $subject = new MusicBrainzStatus();
        $subject->recordFailure();
        self::assertSame(0, $subject->getSkippedFiles());

        $subject->recordSkippedFile();
        self::assertSame(1, $subject->getSkippedFiles());
        self::assertSame(1, $subject->getFailures());
    }
}

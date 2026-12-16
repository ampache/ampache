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

namespace Ampache\Module\Util;

use PHPUnit\Framework\TestCase;

/** A filename pattern with a disk number did not match the files of single disk albums (#2295) */
class VaInfoPatternTest extends TestCase
{
    // a disk folder is not optional, or a missing one would move the artist and album onto the folders above
    public function testADiskFolderIsStillRequired(): void
    {
        self::assertSame([], VaInfo::parse_pattern('/music/Artist/Album/03 - Song.mp3', '%a/%A/%d', '%T - %t'));

        $results = VaInfo::parse_pattern('/music/Artist/Album/1/03 - Song.mp3', '%a/%A/%d', '%T - %t');

        self::assertSame(['Artist', 'Album', '1'], [$results['artist'], $results['album'], $results['disk']]);
    }

    public function testADiskNumberCanHaveTwoDigits(): void
    {
        $results = VaInfo::parse_pattern('/audio/Artist/2001 - Album/12-03 - Song.mp3', '%a/%y - %A', '%d-%T - %t');

        self::assertSame('12', $results['disk']);
        self::assertSame('03', $results['track']);
    }

    public function testASeparatorWithSpacesIsOptionalToo(): void
    {
        $results = VaInfo::parse_pattern('/audio/Artist/2001 - Album/03 - Song.mp3', '%a/%y - %A', '%d - %T - %t');

        self::assertSame('03', $results['track']);
        self::assertSame('Song', $results['title']);
    }

    public function testASingleDiskAlbumMatchesWithoutTheDiskNumber(): void
    {
        $results = VaInfo::parse_pattern('/audio/Artist/2001 - Album/03 - Song.mp3', '%a/%y - %A', '%d_%T - %t');

        self::assertSame('03', $results['track']);
        self::assertSame('Song', $results['title']);
        self::assertSame('Album', $results['album']);
        self::assertSame('Artist', $results['artist']);
    }

    public function testTheDiskNumberIsReadWhenPresent(): void
    {
        $results = VaInfo::parse_pattern('/audio/Artist/2001 - Album/2_03 - Song.mp3', '%a/%y - %A', '%d_%T - %t');

        self::assertSame('2', $results['disk']);
        self::assertSame('03', $results['track']);
        self::assertSame('Song', $results['title']);
        self::assertSame('Album', $results['album']);
    }
}

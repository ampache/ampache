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

namespace Ampache\Module\Slskd;

use PHPUnit\Framework\TestCase;

class DownloadFormatTest extends TestCase
{
    public function testAFolderOfOnlyFlacIsClean(): void
    {
        $names = ['a\01.flac', 'a\02.FLAC', 'a\cover.jpg'];

        static::assertSame('flac', DownloadFormat::format($names));
        static::assertTrue(DownloadFormat::isClean($names));
    }

    public function testAFolderOfOnlyMp3IsClean(): void
    {
        static::assertTrue(DownloadFormat::isClean(['01.mp3', '02.mp3']));
    }

    public function testAFolderWithoutAudioHasNoFormat(): void
    {
        static::assertSame('', DownloadFormat::format(['cover.jpg', 'notes.txt']));
        static::assertFalse(DownloadFormat::isClean([]));
    }

    public function testAnotherSingleFormatIsNotClean(): void
    {
        static::assertSame('m4a', DownloadFormat::format(['01.m4a']));
        static::assertFalse(DownloadFormat::isClean(['01.m4a']));
    }

    public function testFlacAndMp3TogetherAreMixed(): void
    {
        $names = ['01.flac', '02.mp3'];

        static::assertSame(DownloadFormat::MIXED, DownloadFormat::format($names));
        static::assertFalse(DownloadFormat::isClean($names));
        static::assertSame(['flac', 'mp3'], DownloadFormat::extensions($names));
    }
}

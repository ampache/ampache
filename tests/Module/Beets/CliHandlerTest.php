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

namespace Ampache\Module\Beets;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

class CliHandlerTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, array{string, string}}>
     */
    public static function provideFormattedValues(): iterable
    {
        yield 'as `beet ls -f` prints them' => ['320kbps', '3:20', ['320000', '200']];
        yield 'an hour long' => ['128kbps', '62:05', ['128000', '3725']];
        yield 'raw numbers' => ['320000', '200.5', ['320000', '200']];
    }

    /**
     * @param array{string, string} $expected
     */
    #[DataProvider('provideFormattedValues')]
    public function testParseReadsTheBitrateAndLengthAsBpsAndSeconds(string $bitrate, string $length, array $expected): void
    {
        $handler = new ReflectionClass(CliHandler::class)->newInstanceWithoutConstructor();
        new ReflectionProperty($handler, 'fields')->setValue($handler, ['path', 'bitrate', 'length', 'genre']);

        $song = new ReflectionMethod($handler, 'parse')->invoke($handler, '/beets/a.mp3###' . $bitrate . '###' . $length . '###Rock//EOS');

        self::assertSame($expected, [$song['bitrate'], $song['time']]);
    }
}

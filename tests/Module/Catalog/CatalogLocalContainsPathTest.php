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
 */

namespace Ampache\Module\Catalog;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class CatalogLocalContainsPathTest extends TestCase
{
    /**
     * @return array<string, array{string, bool}>
     */
    public static function pathProvider(): array
    {
        return [
            'a file in the root' => ['/music/a.mp3', true],
            'a file in a subfolder' => ['/music/rock/a.mp3', true],
            'the root itself' => ['/music', true],
            'the root with a trailing slash' => ['/music/', true],
            'a sibling that shares the prefix' => ['/music2/a.mp3', false],
            'the parent of the root' => ['/', false],
            'another directory' => ['/etc/passwd', false],
            'a traversal out of the root' => ['/music/../etc/passwd', false],
            'a traversal at the end' => ['/music/rock/..', false],
            'a name that merely contains two dots' => ['/music/a..b.mp3', true],
        ];
    }

    #[DataProvider('pathProvider')]
    public function testContainsPathOnlyAcceptsWhatIsUnderTheRoot(string $path, bool $expected): void
    {
        $catalog       = (new ReflectionClass(Catalog_local::class))->newInstanceWithoutConstructor();
        $catalog->path = '/music/';

        self::assertSame($expected, $catalog->containsPath($path));
    }
}

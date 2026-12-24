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

namespace Ampache\Module\Api;

use Ampache\MockeryTestCase;
use Ampache\Module\Api\OpenSubsonic\MusicFolderResolver as OpenSubsonicMusicFolderResolver;
use Ampache\Module\Api\Subsonic\MusicFolderResolver;
use Ampache\Repository\Model\User;

class SubsonicQueryParameterTest extends MockeryTestCase
{
    public function testEmptyOrMissingValueIsDropped(): void
    {
        $this->assertNull(SubsonicApiApplication::parseParameter('query='));
        $this->assertNull(SubsonicApiApplication::parseParameter('query'));
        $this->assertNull(SubsonicApiApplication::parseParameter('=0'));
    }

    public function testMusicFolderZeroIsEveryFolder(): void
    {
        $user = $this->mock(User::class);
        $user->shouldReceive('get_catalogs')->with('music')->andReturn([1, 2]);

        foreach ([new MusicFolderResolver(), new OpenSubsonicMusicFolderResolver()] as $resolver) {
            $this->assertSame([1, 2], $resolver->musicFolders(['musicFolderId' => '0'], $user));
            $this->assertSame(0, $resolver->musicFolderId(['musicFolderId' => '0'], $user));
        }
    }

    // a count of 0 would mean no limit further down
    public function testPageSizeOfZeroIsTheDefault(): void
    {
        $this->assertSame(10, SubsonicApiApplication::pageSize(['size' => '0'], 'size', 10));
        $this->assertSame(10, SubsonicApiApplication::pageSize([], 'size', 10));
        $this->assertSame(3, SubsonicApiApplication::pageSize(['size' => '3'], 'size', 10));
    }

    public function testValueIsDecoded(): void
    {
        $this->assertSame(['query', 'a b'], SubsonicApiApplication::parseParameter('query=a%20b'));
    }

    public function testValueKeepsItsEqualSign(): void
    {
        $this->assertSame(['query', 'a=b'], SubsonicApiApplication::parseParameter('query=a=b'));
    }

    public function testZeroIsKept(): void
    {
        $this->assertSame(['rating', '0'], SubsonicApiApplication::parseParameter('rating=0'));
        $this->assertSame(['songIndexToRemove', '0'], SubsonicApiApplication::parseParameter('songIndexToRemove=0'));
    }
}

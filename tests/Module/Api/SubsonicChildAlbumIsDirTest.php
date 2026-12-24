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

use Ampache\Config\AmpConfig;
use Ampache\MockeryTestCase;
use Ampache\Module\Database\database_object;
use Ampache\Repository\AlbumRepositoryInterface;
use Ampache\Repository\BookmarkRepositoryInterface;
use Ampache\Repository\FolderRepositoryInterface;
use Ampache\Repository\LabelRepositoryInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\SongRepositoryInterface;
use ReflectionMethod;
use ReflectionProperty;

/**
 * An album seen as a folder entry is a directory in JSON too, as it already was in XML.
 */
class SubsonicChildAlbumIsDirTest extends MockeryTestCase
{
    private mixed $memoryCache = null;

    public function testAnAlbumChildIsADirectory(): void
    {
        // the rating, flag and genre of the album come from the cache, so no database is needed
        $this->memoryCache = AmpConfig::get('memory_cache');
        AmpConfig::set('memory_cache', true, true);
        new ReflectionProperty(database_object::class, '_enabled')->setValue(null, null);
        foreach (['rating_album_user0' => [0], 'rating_album_all' => [0], 'userflag_album_user0' => [false], 'object_tags_album' => []] as $key => $value) {
            database_object::add_to_cache($key, 51, $value);
        }

        $album     = $this->mock(Album::class)->shouldIgnoreMissing();
        $album->id = 51;
        $songs     = $this->mock(SongRepositoryInterface::class);
        $repos     = [$this->mock(AlbumRepositoryInterface::class), $this->mock(FolderRepositoryInterface::class)];
        $fields    = new OpenSubsonic_Fields($this->mock(BookmarkRepositoryInterface::class), $this->mock(LabelRepositoryInterface::class));

        foreach ([new OpenSubsonic_Json_Data($repos[0], $repos[1], $fields, $songs), new Subsonic_Json_Data($repos[0], $repos[1], $songs, $fields)] as $data) {
            self::assertTrue(new ReflectionMethod($data, '_getChildAlbum')->invoke($data, $album)['isDir']);
        }
    }

    // the next test finds the cache setting and content as they were before this one
    protected function tearDown(): void
    {
        AmpConfig::set('memory_cache', $this->memoryCache, true);
        new ReflectionProperty(database_object::class, '_enabled')->setValue(null, null);
        database_object::clear_cache();
        parent::tearDown();
    }
}

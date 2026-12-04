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

namespace Ampache\Database;

use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Module\Database\RandomIdSampler;
use Ampache\Repository\AlbumRepository;
use Psr\Log\NullLogger;

/**
 * The whole-table recount creates the disks the songs imply, with their subtitle, and leaves existing disks alone.
 */
class AlbumDiskBackfillDatabaseTest extends SearchDatabaseTestCase
{
    public function testGarbageCollectionDropsOnlyDisksNoSongUses(): void
    {
        $catalog = self::insert('catalog', ['name' => 'Gc disks', 'catalog_type' => 'local', 'rename_pattern' => '', 'sort_pattern' => '']);
        $album   = self::insert('album', ['name' => 'Gc Album', 'catalog' => $catalog, 'enabled' => 1]);
        self::insert('song', ['file' => '/gcd1.mp3', 'catalog' => $catalog, 'album' => $album, 'disk' => 1, 'enabled' => 1]);
        $used   = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => $catalog]);
        $unused = self::insert('album_disk', ['album_id' => $album, 'disk' => 2, 'catalog' => $catalog]);

        $connection = new DbaDatabaseConnection();
        (new AlbumRepository($connection, new NullLogger(), new RandomIdSampler($connection)))->collectGarbage();

        $ids = array_map('intval', self::$pdo->query('SELECT `id` FROM `album_disk` WHERE `album_id` = ' . $album)->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame([$used], $ids);
        self::assertNotContains($unused, $ids);
    }

    public function testMissingDisksAreCreatedAndExistingOnesKept(): void
    {
        $catalog = self::insert('catalog', ['name' => 'Backfill', 'catalog_type' => 'local', 'rename_pattern' => '', 'sort_pattern' => '']);
        $album   = self::insert('album', ['name' => 'Two Disks', 'catalog' => $catalog, 'enabled' => 1]);
        $one     = self::insert('song', ['file' => '/bf1.mp3', 'catalog' => $catalog, 'album' => $album, 'disk' => 1, 'enabled' => 1]);
        $two     = self::insert('song', ['file' => '/bf2.mp3', 'catalog' => $catalog, 'album' => $album, 'disk' => 2, 'enabled' => 1]);
        self::insert('song_data', ['song_id' => $one, 'disksubtitle' => 'Kept subtitle']);
        self::insert('song_data', ['song_id' => $two, 'disksubtitle' => 'Second subtitle']);
        $existing = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => $catalog, 'disksubtitle' => 'Original']);

        $connection = new DbaDatabaseConnection();
        (new AlbumRepository($connection, new NullLogger(), new RandomIdSampler($connection)))->updateAllCounts();

        $rows = self::$pdo->query('SELECT `id`, `disk`, `disksubtitle` FROM `album_disk` WHERE `album_id` = ' . $album . ' ORDER BY `disk`')->fetchAll(\PDO::FETCH_ASSOC);
        self::assertCount(2, $rows);
        self::assertSame($existing, (int) $rows[0]['id']);
        self::assertSame('Original', $rows[0]['disksubtitle']);
        self::assertSame('Second subtitle', $rows[1]['disksubtitle']);
    }
}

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

use Ampache\Module\Catalog\CatalogCounter;
use Ampache\Module\Catalog\CountableTableEnum;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Repository\UpdateInfoRepositoryInterface;
use Ampache\Repository\UserRepositoryInterface;
use Mockery;

/**
 * An album is counted once however many enabled songs it holds, and only when one of them passes the update time.
 */
class CatalogCounterAlbumDatabaseTest extends SearchDatabaseTestCase
{
    public function testAlbumsAreCountedOncePerPlayableAlbum(): void
    {
        $catalog = self::insert('catalog', ['name' => 'Counter', 'catalog_type' => 'local', 'rename_pattern' => '', 'sort_pattern' => '']);
        $many    = self::insert('album', ['name' => 'Many', 'catalog' => $catalog, 'enabled' => 1]);
        $off     = self::insert('album', ['name' => 'Disabled', 'catalog' => $catalog, 'enabled' => 1]);
        $old     = self::insert('album', ['name' => 'Old', 'catalog' => $catalog, 'enabled' => 1]);
        self::insert('song', ['file' => '/c1.mp3', 'catalog' => $catalog, 'album' => $many, 'enabled' => 1, 'update_time' => 100]);
        self::insert('song', ['file' => '/c2.mp3', 'catalog' => $catalog, 'album' => $many, 'enabled' => 1, 'update_time' => 100]);
        self::insert('song', ['file' => '/c3.mp3', 'catalog' => $catalog, 'album' => $off, 'enabled' => 0, 'update_time' => 100]);
        self::insert('song', ['file' => '/c4.mp3', 'catalog' => $catalog, 'album' => $old, 'enabled' => 1, 'update_time' => 500]);

        $counter = new CatalogCounter(new DbaDatabaseConnection(), Mockery::mock(UpdateInfoRepositoryInterface::class), Mockery::mock(UserRepositoryInterface::class));

        self::assertSame(2, $counter->countForCatalog(CountableTableEnum::ALBUM, $catalog));
        self::assertSame(1, $counter->countForCatalog(CountableTableEnum::ALBUM, $catalog, 200), 'only the album with a song updated by then');
        self::assertSame(1, $counter->countForCatalog(CountableTableEnum::ALBUM, $catalog, 0, 1), 'the limit still applies');
    }
}

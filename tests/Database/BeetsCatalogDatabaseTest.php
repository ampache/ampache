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

use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Catalog\Catalog_beets;
use Ampache\Module\Catalog\Catalog_beetsremote;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Repository\CatalogRepository;
use Ampache\Repository\CatalogRepositoryInterface;
use Mockery;

/**
 * A beets catalog reads its database file or server uri back from its settings table when it is loaded.
 */
class BeetsCatalogDatabaseTest extends SongLibraryDatabaseTestCase
{
    public function testALocalBeetsCatalogKnowsItsDatabaseFile(): void
    {
        self::$pdo->exec('CREATE TABLE IF NOT EXISTS `catalog_beets` (`id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `beetsdb` varchar(255) NOT NULL, `catalog_id` int NOT NULL)');
        $catalog = self::insert('catalog', ['name' => 'Beets', 'catalog_type' => 'beets', 'rename_pattern' => '', 'sort_pattern' => '']);
        self::insert('catalog_beets', ['beetsdb' => '/music/library.db', 'catalog_id' => $catalog]);

        self::assertSame('/music/library.db', new Catalog_beets($catalog)->get_path());
    }

    public function testARemoteBeetsCatalogKnowsItsServerUri(): void
    {
        self::$pdo->exec('CREATE TABLE IF NOT EXISTS `catalog_beetsremote` (`id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `uri` varchar(255) NOT NULL, `catalog_id` int NOT NULL)');
        $catalog = self::insert('catalog', ['name' => 'Remote', 'catalog_type' => 'beetsremote', 'rename_pattern' => '', 'sort_pattern' => '']);
        self::insert('catalog_beetsremote', ['uri' => 'http://beets.local:8337', 'catalog_id' => $catalog]);

        self::assertSame('http://beets.local:8337', new Catalog_beetsremote($catalog)->get_path());
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->provide(CatalogRepositoryInterface::class, new CatalogRepository(new DbaDatabaseConnection(), Mockery::mock(ConfigContainerInterface::class)));
    }
}

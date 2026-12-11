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

use Ampache\Config\AmpConfig;
use Ampache\Repository\CatalogRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;

/**
 * With catalogs disabled, a browse leaves out what only a disabled catalog holds and keeps an artist that also has an enabled one.
 */
class BrowseDisabledCatalogDatabaseTest extends BrowseDatabaseTestCase
{
    /** @var array<string, int> */
    private static array $catalogIds = [];

    /** @var array<string, array<string, int>> ids by type and label */
    private static array $ids = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalogs = self::$catalogIds = ['on' => self::insert('catalog', ['name' => 'on', 'catalog_type' => 'local', 'enabled' => 1]), 'off' => self::insert('catalog', ['name' => 'off', 'catalog_type' => 'local', 'enabled' => 0])];
        foreach (['on' => 'on', 'off' => 'off', 'both' => 'off'] as $label => $home) {
            $artist = self::insert('artist', ['name' => $label]);
            $album  = self::insert('album', ['name' => $label, 'album_artist' => $artist, 'catalog' => $catalogs[$home]]);
            $disk   = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => $catalogs[$home]]);
            $song   = self::insert('song', ['file' => '/' . $label . '.mp3', 'catalog' => $catalogs[$home], 'album' => $album, 'album_disk' => $disk, 'artist' => $artist, 'title' => $label, 'enabled' => 1]);
            self::insert('catalog_map', ['catalog_id' => $catalogs[$home], 'object_id' => $artist, 'object_type' => 'artist']);
            self::$ids['song'][$label]       = $song;
            self::$ids['album'][$label]      = $album;
            self::$ids['album_disk'][$label] = $disk;
            self::$ids['artist'][$label]     = $artist;
        }

        // one artist works in both catalogs
        self::insert('catalog_map', ['catalog_id' => $catalogs['on'], 'object_id' => self::$ids['artist']['both'], 'object_type' => 'artist']);
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function types(): array
    {
        return [
            'song' => ['song', ['on']],
            'album' => ['album', ['on']],
            'album_disk' => ['album_disk', ['on']],
            'artist' => ['artist', ['on', 'both']],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('types')]
    public function testADisabledCatalogIsLeftOut(string $type, array $expected): void
    {
        AmpConfig::set('catalog_disable', true, true);

        try {
            $got = $this->browse($type, []);
        } finally {
            AmpConfig::set('catalog_disable', false, true);
        }

        $this->assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$ids[$type][$label], $expected), $got);
    }

    #[DataProvider('types')]
    public function testEverythingIsListedWhenCatalogsAreNotDisabled(string $type): void
    {
        AmpConfig::set('catalog_disable', false, true);

        $this->assertEqualsCanonicalizing(array_values(self::$ids[$type]), $this->browse($type, []));
    }

    protected function setUp(): void
    {
        parent::setUp();

        // the base case answers every repository call with an empty list, and the enabled catalogs are read once per process
        $catalogs = $this->createMock(CatalogRepositoryInterface::class);
        $catalogs->method('getIds')->willReturn([self::$catalogIds['on']]);
        $base = $GLOBALS['dic'];
        $dic  = $this->createMock(ContainerInterface::class);
        $dic->method('get')->willReturnCallback(static fn(string $id): object => ($id === CatalogRepositoryInterface::class) ? $catalogs : $base->get($id));
        $GLOBALS['dic'] = $dic;
    }
}

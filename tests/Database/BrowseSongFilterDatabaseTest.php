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

use Ampache\Module\Database\Query\Query;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Name and date filters of an album, album disk or artist browse return each item once, however many songs it has.
 */
class BrowseSongFilterDatabaseTest extends BrowseDatabaseTestCase
{
    /** @var array<string, int> catalog by album name */
    private const array ALBUM_CATALOG = ['Aardvark' => 1, 'Banjo' => 2, 'Alpine' => 1, 'Empty' => 1];
    private const int NOW             = 1_800_000_000;

    /**
     * @var list<array{0: string, 1: string, 2: int, 3: int, 4: int}> album, artist, catalog, days since it was added, days since it was updated
     */
    private const array SONGS = [
        ['Aardvark', 'Alpha', 1, 5, 2],
        ['Aardvark', 'Alpha', 1, 50, 25],
        ['Aardvark', 'Alpha', 1, 100, 50],
        ['Banjo', 'Beta', 2, 30, 15],
        ['Banjo', 'Apex', 2, 40, 20],
        ['Banjo', 'Alpha', 2, 60, 30],
        ['Alpine', 'Apex', 1, 2, 1],
    ];

    /** @var array<string, array<string, int>> ids by type and name */
    private static array $ids = [];

    /**
     * @return array<string, array{string}>
     */
    public static function artistSorts(): array
    {
        return ['album' => ['album'], 'album_disk' => ['album_disk']];
    }

    /**
     * @return array<string, array{string, string, string, int}> type, filter, value, catalog
     */
    public static function filters(): array
    {
        $cases = [];
        foreach (['album', 'album_disk', 'artist'] as $type) {
            foreach (['starts_with', 'not_starts_with'] as $filter) {
                foreach ([0, 1, 2] as $catalog) {
                    $cases[sprintf('%s %s catalog %d', $type, $filter, $catalog)] = [$type, $filter, 'A', $catalog];
                }
            }

            foreach (['add_gt', 'add_lt', 'update_gt', 'update_lt'] as $filter) {
                foreach ([3, 20, 45] as $days) {
                    $cases[sprintf('%s %s %d days', $type, $filter, $days)] = [$type, $filter, (string) ($days), 0];
                }
            }
        }

        return $cases;
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalogs = [
            1 => self::insert('catalog', ['name' => 'one', 'catalog_type' => 'local', 'enabled' => 1]),
            2 => self::insert('catalog', ['name' => 'two', 'catalog_type' => 'local', 'enabled' => 1]),
        ];
        foreach (['Alpha', 'Beta', 'Apex', 'Zed'] as $name) {
            self::$ids['artist'][$name] = self::insert('artist', ['name' => $name]);
        }

        foreach (self::ALBUM_CATALOG as $name => $catalog) {
            $album = self::insert('album', ['name' => $name, 'album_artist' => self::$ids['artist']['Alpha'], 'catalog' => $catalogs[$catalog]]);

            self::$ids['album'][$name]      = $album;
            self::$ids['album_disk'][$name] = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => $catalogs[$catalog]]);
        }

        foreach (self::SONGS as $number => [$album, $artist, $catalog, $added, $updated]) {
            $song = self::insert('song', [
                'file' => '/' . $number . '.mp3',
                'catalog' => $catalogs[$catalog],
                'album' => self::$ids['album'][$album],
                'album_disk' => self::$ids['album_disk'][$album],
                'artist' => self::$ids['artist'][$artist],
                'title' => 'song' . $number,
                'enabled' => 1,
                'addition_time' => self::NOW - ($added * 86400),
                'update_time' => self::NOW - ($updated * 86400),
            ]);
            self::insert('artist_map', ['artist_id' => self::$ids['artist'][$artist], 'object_id' => $song, 'object_type' => 'song']);
        }
    }

    private static function holds(string $type, string $name, string $filter, string $value, int $catalog): bool
    {
        // the songs an album, an album disk or an artist is reached through
        $songs = array_values(array_filter(
            self::SONGS,
            static fn(array $song): bool => ($type === 'artist') ? $song[1] === $name : $song[0] === $name
        ));

        switch ($filter) {
            case 'starts_with':
            case 'not_starts_with':
                if (str_starts_with($name, $value) !== ($filter === 'starts_with')) {
                    return false;
                }

                if ($catalog === 0) {
                    return true;
                }

                // an album is in the catalog it is stored in, a disk or an artist where its songs are
                return ($type === 'album')
                    ? self::ALBUM_CATALOG[$name] === $catalog
                    : array_any($songs, static fn(array $song): bool => $song[2] === $catalog);
            default:
                $column = str_starts_with($filter, 'add') ? 3 : 4;

                return array_any($songs, static fn(array $song): bool => str_ends_with($filter, '_gt') ? $song[$column] <= (int) $value : $song[$column] >= (int) $value);
        }
    }

    #[DataProvider('filters')]
    public function testEachItemComesBackOnce(string $type, string $filter, string $value, int $catalog): void
    {
        $isDate = str_contains($filter, '_gt') || str_contains($filter, '_lt');
        $input  = $isDate ? (string) (self::NOW - ((int) $value * 86400)) : $value;

        // a browse with an offset or a limit reads `offset_limit` from the config only for display
        $got = $this->browse($type, [$filter => $input], false, $catalog);

        $expected = [];
        foreach (array_keys(self::$ids[$type]) as $name) {
            if (self::holds($type, $name, $filter, $value, $catalog)) {
                $expected[] = self::$ids[$type][$name];
            }
        }

        $this->assertEqualsCanonicalizing($expected, $got, 'each item exactly once');
    }

    #[DataProvider('artistSorts')]
    public function testSortByArtistOrdersByTheFirstArtistOfTheSongsOnce(string $type): void
    {
        $query = new Query(0, false);
        $query->set_type($type);
        $query->set_sort('artist', 'ASC');
        $ids = array_map('intval', $query->get_objects());

        // Aardvark has Alpha, Banjo has Alpha, Apex and Beta, Alpine has Apex, Empty has none
        $labels = array_flip(self::$ids[$type]);
        $order  = array_map(static fn(int $id): string => $labels[$id], $ids);

        $this->assertCount(count(self::$ids[$type]), $ids, 'each item once');
        // Aardvark and Banjo both start at Alpha, so their order between them is not defined
        $this->assertSame('Empty', $order[0]);
        $this->assertSame('Alpine', $order[3]);
        $this->assertEqualsCanonicalizing(['Aardvark', 'Banjo'], array_slice($order, 1, 2));
    }
}

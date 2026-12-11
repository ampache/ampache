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
use ReflectionProperty;

/**
 * Every sort of the song, album, album disk and artist browse returns each row once, and the common sorts put them in order.
 */
class BrowseSortDatabaseTest extends BrowseDatabaseTestCase
{
    /** @var array<string, list<int>> every id of a type, in insertion order */
    private static array $ids = [];

    /** @var array<string, array<int, string>> name by type and id */
    private static array $names = [];

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function nameSorts(): array
    {
        return [
            'song title' => ['song', 'title'],
            'song name' => ['song', 'name'],
            'album name' => ['album', 'name'],
            'album disk name' => ['album_disk', 'name'],
            'artist name' => ['artist', 'name'],
        ];
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'sorting', 'catalog_type' => 'local', 'enabled' => 1]);
        $artists = [];
        foreach (['Cobra', 'Adder', 'Boa'] as $name) {
            $artists[$name]                         = self::insert('artist', ['name' => $name]);
            self::$ids['artist'][]                  = $artists[$name];
            self::$names['artist'][$artists[$name]] = $name;
        }

        $number = 0;
        foreach ([['Zebra', 'Cobra', 2001], ['Yak', 'Adder', 1999], ['Xerus', 'Boa', 2010], ['Walrus', 'Cobra', 2005]] as [$albumName, $artist, $year]) {
            $album                              = self::insert('album', ['name' => $albumName, 'album_artist' => $artists[$artist], 'catalog' => $catalog, 'year' => $year, 'time' => $year % 400]);
            $disk                               = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => $catalog, 'time' => $year % 400]);
            self::$ids['album'][]               = $album;
            self::$ids['album_disk'][]          = $disk;
            self::$names['album'][$album]       = $albumName;
            self::$names['album_disk'][$disk]   = $albumName;
            foreach ([1, 2] as $track) {
                ++$number;
                $title = sprintf('%s song %d', $albumName, $track);
                $song  = self::insert('song', [
                    'file' => '/sort' . $number . '.mp3',
                    'catalog' => $catalog,
                    'album' => $album,
                    'album_disk' => $disk,
                    'artist' => $artists[$artist],
                    'title' => $title,
                    'track' => $track,
                    'year' => $year,
                    'time' => 100 + ($number * 7) % 50,
                    'enabled' => 1,
                    'addition_time' => 1_700_000_000 + ($number * 1000),
                ]);
                self::$ids['song'][]            = $song;
                self::$names['song'][$song]     = $title;
                self::insert('artist_map', ['artist_id' => $artists[$artist], 'object_id' => $song, 'object_type' => 'song']);
                if ($number % 2 === 0) {
                    self::insert('rating', ['user' => 1, 'object_type' => 'song', 'object_id' => $song, 'rating' => $number % 5 + 1]);
                    self::insert('user_flag', ['user' => 1, 'object_type' => 'song', 'object_id' => $song, 'date' => 1_700_000_000]);
                }
            }

            self::insert('album_map', ['album_id' => $album, 'object_id' => $artists[$artist], 'object_type' => 'song']);
            self::insert('album_map', ['album_id' => $album, 'object_id' => $artists[$artist], 'object_type' => 'album']);
            self::insert('artist_map', ['artist_id' => $artists[$artist], 'object_id' => $album, 'object_type' => 'album']);
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function sorts(): array
    {
        $cases = [];
        foreach (['song', 'album', 'album_disk', 'artist'] as $type) {
            $query = new Query(0, false);
            $query->set_type($type);
            $sorts = (new ReflectionProperty(Query::class, 'queryType'))->getValue($query)?->get_sorts() ?? [];
            foreach ($sorts as $sort) {
                foreach (['ASC', 'DESC'] as $order) {
                    $cases[sprintf('%s by %s %s', $type, $sort, $order)] = [$type, $sort, $order];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('sorts')]
    public function testASortKeepsEveryRowOnce(string $type, string $sort, string $order): void
    {
        $query = new Query(0, false);
        $query->set_type($type);
        $query->set_sort($sort, $order, false);

        $ids      = array_map('intval', $query->get_objects());
        $expected = self::$ids[$type];
        sort($expected);
        $actual = $ids;
        sort($actual);

        self::assertSame($expected, $actual, sprintf('%s sorted by %s %s lost or repeated rows', $type, $sort, $order));
    }

    #[DataProvider('nameSorts')]
    public function testNameSortsOrderByName(string $type, string $sort): void
    {
        $expected = self::$names[$type];
        asort($expected);

        foreach (['ASC' => $expected, 'DESC' => array_reverse($expected, true)] as $order => $want) {
            $query = new Query(0, false);
            $query->set_type($type);
            $query->set_sort($sort, $order, false);

            self::assertSame(array_keys($want), array_map('intval', $query->get_objects()), sprintf('%s by %s %s', $type, $sort, $order));
        }
    }

    public function testSongsSortByYearThenAscendingOrder(): void
    {
        $query = new Query(0, false);
        $query->set_type('song');
        $query->set_sort('year', 'DESC', false);

        $years = array_map(static fn(int $id): int => (int) self::$pdo->query('SELECT `year` FROM `song` WHERE `id` = ' . $id)->fetchColumn(), array_map('intval', $query->get_objects()));
        $copy  = $years;
        rsort($copy);

        self::assertSame($copy, $years);
    }
}

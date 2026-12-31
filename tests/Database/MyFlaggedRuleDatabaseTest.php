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

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The `my_flagged_*` rules match an item when the searching user flagged it or a song, album or artist under it,
 * and the "false" form leaves out every item that has any such flag.
 */
class MyFlaggedRuleDatabaseTest extends SearchDatabaseTestCase
{
    /**
     * @var array<string, array{songs: list<bool>, album: bool, artist: bool}> which songs, album and artist the user flagged
     */
    private const array ITEMS = [
        'mixed' => ['songs' => [true, false], 'album' => false, 'artist' => false],
        'plain' => ['songs' => [false, false], 'album' => true, 'artist' => false],
        'loved' => ['songs' => [true, true], 'album' => false, 'artist' => true],
        'bare' => ['songs' => [false], 'album' => false, 'artist' => false],
    ];

    /** @var array<string, array<string, int>> ids by type and label, a song as item-number */
    private static array $ids = [];

    /**
     * @return array<string, array{string, string, string, list<string>}> type, rule, operator, expected labels
     */
    public static function cases(): array
    {
        $cases = [];
        foreach (['song', 'album', 'album_disk', 'artist'] as $type) {
            foreach (['my_flagged_song', 'my_flagged_album', 'my_flagged_artist'] as $rule) {
                foreach (['true', 'false'] as $operator) {
                    $cases[sprintf('%s %s %s', $type, $rule, $operator)] = [$type, $rule, $operator, self::expected($type, substr($rule, 11), $operator === 'true')];
                }
            }
        }

        return $cases;
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        foreach (self::ITEMS as $label => $item) {
            $artist = self::insert('artist', ['name' => $label]);
            $album  = self::insert('album', ['name' => $label, 'album_artist' => $artist, 'catalog' => $catalog]);
            $disk   = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => $catalog]);
            self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $album, 'object_type' => 'album']);
            self::insert('album_map', ['album_id' => $album, 'object_id' => $artist, 'object_type' => 'album']);
            self::insert('album_map', ['album_id' => $album, 'object_id' => $artist, 'object_type' => 'song']);
            self::$ids['album'][$label]      = $album;
            self::$ids['album_disk'][$label] = $disk;
            self::$ids['artist'][$label]     = $artist;
            // the album disk search reads the flags on disks, so a flagged album is flagged on its disk as well
            foreach ([['album', $album, $item['album']], ['album_disk', $disk, $item['album']], ['artist', $artist, $item['artist']]] as [$type, $id, $flagged]) {
                if ($flagged) {
                    self::insert('user_flag', ['user' => 2, 'object_id' => $id, 'object_type' => $type, 'date' => time()]);
                }
            }

            foreach ($item['songs'] as $number => $flagged) {
                $song = self::insert('song', ['file' => '/' . $label . $number . '.mp3', 'catalog' => $catalog, 'album' => $album, 'album_disk' => $disk, 'artist' => $artist, 'title' => $label . $number, 'enabled' => 1]);
                self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $song, 'object_type' => 'song']);
                self::$ids['song'][$label . $number] = $song;
                if ($flagged) {
                    self::insert('user_flag', ['user' => 2, 'object_id' => $song, 'object_type' => 'song', 'date' => time()]);
                }
            }
        }

        // another user's flags must not count for the searching user
        self::insert('user_flag', ['user' => 99, 'object_id' => self::$ids['song']['bare0'], 'object_type' => 'song', 'date' => time()]);
        self::insert('user_flag', ['user' => 99, 'object_id' => self::$ids['album']['bare'], 'object_type' => 'album', 'date' => time()]);
    }

    /**
     * @return list<string>
     */
    private static function expected(string $type, string $level, bool $flagged): array
    {
        $labels = [];
        foreach (self::ITEMS as $name => $item) {
            if ($type === 'song') {
                foreach ($item['songs'] as $number => $songFlagged) {
                    $has = ($level === 'song') ? $songFlagged : $item[$level];
                    if ($has === $flagged) {
                        $labels[] = $name . $number;
                    }
                }

                continue;
            }

            $has = ($level === 'song') ? in_array(true, $item['songs'], true) : $item[$level];
            if ($has === $flagged) {
                $labels[] = $name;
            }
        }

        return $labels;
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('cases')]
    public function testTheRuleFollowsTheFlagsOfTheLevelItNames(string $type, string $rule, string $operator, array $expected): void
    {
        $got = $this->search($type, $rule, $operator, '1');

        self::assertSame(count($got), count(array_unique($got)), 'an item is listed once');
        $this->assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$ids[$type][$label], $expected), $got);
    }
}

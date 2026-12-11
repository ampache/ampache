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
 * The skip rules of an album, album disk or artist read the songs under it: the total of their skips, or the newest
 * date of one. An artist owns a song it sings and every song on an album it is album artist of, once each.
 */
class LibraryHistoryRollupDatabaseTest extends SearchDatabaseTestCase
{
    /** @var array<string, string> album artist by album; Z has no songs */
    private const array ALBUM_ARTISTS = ['X' => 'A', 'Y' => 'B', 'Z' => 'C', 'W' => 'A'];

    private const int OTHER_USER = 99;

    /**
     * @var array<string, array{album: string, artist: string, skips: int[], streams: int[], other: int[]}> days ago of this user's skips and streams, and of another user's skips
     */
    private const array SONGS = [
        'x1' => ['album' => 'X', 'artist' => 'A', 'skips' => [10], 'streams' => [1], 'other' => []],
        'x2' => ['album' => 'X', 'artist' => 'B', 'skips' => [40, 41], 'streams' => [], 'other' => []],
        'y1' => ['album' => 'Y', 'artist' => 'B', 'skips' => [60], 'streams' => [50, 51], 'other' => [1, 2]],
        'w1' => ['album' => 'W', 'artist' => 'C', 'skips' => [3], 'streams' => [], 'other' => []],
    ];
    private const int USER = 2;

    /** @var array<string, array<string, int>> ids by search type and label */
    private static array $ids = [];

    /**
     * @return array<string, array{string, string, string, int}> type, rule, operator, input
     */
    public static function counts(): array
    {
        $cases = [];
        foreach (['album', 'album_disk', 'artist'] as $type) {
            foreach (['myskipped_times', 'myplayed_or_skipped_times'] as $rule) {
                foreach (['gte', 'lte', 'equal', 'ne', 'gt', 'lt'] as $operator) {
                    foreach ([0, 1, 3, 5] as $input) {
                        $cases[sprintf('%s %s %s %d', $type, $rule, $operator, $input)] = [$type, $rule, $operator, (string) $input];
                    }
                }
            }
        }

        return $cases;
    }

    /**
     * @return array<string, array{string, string, string}> type, rule, operator
     */
    public static function dates(): array
    {
        $cases = [];
        foreach (['album', 'album_disk', 'artist'] as $type) {
            foreach (['last_skip', 'last_play_or_skip'] as $rule) {
                foreach (['lt', 'gt', 'notlt', 'notgt'] as $operator) {
                    $cases[sprintf('%s %s %s', $type, $rule, $operator)] = [$type, $rule, $operator];
                }
            }
        }

        return $cases;
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $artists = [];
        foreach (['A', 'B', 'C'] as $name) {
            $artists[$name]             = self::insert('artist', ['name' => $name]);
            self::$ids['artist'][$name] = $artists[$name];
        }

        $albums = [];
        foreach (self::ALBUM_ARTISTS as $name => $artist) {
            $albums[$name] = self::insert('album', ['name' => $name, 'album_artist' => $artists[$artist], 'catalog' => $catalog]);
            $disk          = self::insert('album_disk', ['album_id' => $albums[$name], 'disk' => 1, 'catalog' => $catalog]);

            self::$ids['album'][$name]      = $albums[$name];
            self::$ids['album_disk'][$name] = $disk;
            self::insert('artist_map', ['artist_id' => $artists[$artist], 'object_id' => $albums[$name], 'object_type' => 'album']);
            $disks[$name] = $disk;
        }

        $date = 0;
        foreach (self::SONGS as $label => $data) {
            $song = self::insert('song', ['file' => '/' . $label . '.mp3', 'catalog' => $catalog, 'album' => $albums[$data['album']], 'album_disk' => $disks[$data['album']], 'artist' => $artists[$data['artist']], 'title' => $label, 'enabled' => 1]);
            self::insert('artist_map', ['artist_id' => $artists[$data['artist']], 'object_id' => $song, 'object_type' => 'song']);
            foreach ([['skip', self::USER, $data['skips']], ['stream', self::USER, $data['streams']], ['skip', self::OTHER_USER, $data['other']]] as [$countType, $user, $days]) {
                foreach ($days as $daysAgo) {
                    self::insert('object_count', ['object_type' => 'song', 'object_id' => $song, 'date' => time() - ($daysAgo * 86400) - (++$date), 'user' => $user, 'agent' => 'test', 'count_type' => $countType]);
                }
            }
        }
    }

    /**
     * @return string[] labels of the songs counted for an item
     */
    private static function songsOf(string $type, string $name): array
    {
        $songs = [];
        foreach (self::SONGS as $label => $data) {
            $owned = ($type === 'artist')
                ? $data['artist'] === $name || self::ALBUM_ARTISTS[$data['album']] === $name
                : $data['album'] === $name;
            if ($owned) {
                $songs[] = $label;
            }
        }

        return $songs;
    }

    #[DataProvider('counts')]
    public function testCountRulesTotalTheSongsUnderTheItem(string $type, string $rule, string $operator, string $input): void
    {
        $expected = [];
        foreach (array_keys(self::$ids[$type]) as $name) {
            $count = 0;
            foreach (self::songsOf($type, $name) as $song) {
                $count += count(self::SONGS[$song]['skips']) + (($rule === 'myplayed_or_skipped_times') ? count(self::SONGS[$song]['streams']) : 0);
            }

            $holds = match ($operator) {
                'gte' => $count >= (int) $input,
                'lte' => $count <= (int) $input,
                'equal' => $count === (int) $input,
                'ne' => $count !== (int) $input,
                'gt' => $count > (int) $input,
                default => $count < (int) $input,
            };
            if ($holds) {
                $expected[] = self::$ids[$type][$name];
            }
        }

        $got = $this->search($type, $rule, $operator, $input);

        $this->assertEqualsCanonicalizing($expected, array_values(array_unique($got)));
    }

    #[DataProvider('dates')]
    public function testDateRulesUseTheNewestEventUnderTheItem(string $type, string $rule, string $operator): void
    {
        $expected = [];
        foreach (array_keys(self::$ids[$type]) as $name) {
            $days = [];
            foreach (self::songsOf($type, $name) as $song) {
                $days = [...$days, ...self::SONGS[$song]['skips'], ...(($rule === 'last_play_or_skip') ? self::SONGS[$song]['streams'] : [])];
            }

            // the newest event is the fewest days ago
            $last  = ($days === []) ? null : min($days);
            $older = $last !== null && $last > 20;
            $newer = $last !== null && $last < 20;
            $holds = match ($operator) {
                'lt' => $older,
                'gt' => $newer,
                'notlt' => !$older,
                default => !$newer,
            };
            if ($holds) {
                $expected[] = self::$ids[$type][$name];
            }
        }

        $this->assertEqualsCanonicalizing($expected, array_values(array_unique($this->search($type, $rule, $operator, '20'))));
    }
}

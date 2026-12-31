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
 * The album rules that read a plain `album` column, a song date or an image: three albums with different values for each.
 */
class AlbumColumnRuleDatabaseTest extends SearchDatabaseTestCase
{
    private const int DAY = 86400;

    /** @var array<string, int> album ids by label */
    private static array $albums = [];

    /**
     * @return array<string, array{string, string, string, string[]}> rule, operator, input, expected labels
     */
    public static function rules(): array
    {
        return [
            'title contains' => ['title', 'contain', 'eta', ['b']],
            'title also reads the prefix' => ['title', 'contain', 'The Alpha', ['a']],
            'title starts with' => ['title', 'start', 'Gam', ['c']],
            'title ends with' => ['title', 'end', 'ta', ['b']],
            'title is' => ['title', 'equal', 'Alpha', ['a']],
            'title is not' => ['title', 'not equal', 'Alpha', ['b', 'c']],
            'title does not contain' => ['title', 'notcontain', 'a', []],
            'title matches a pattern' => ['title', 'regexp', '^(Alpha|Gamma)$', ['a', 'c']],
            'title does not match a pattern' => ['title', 'notregexp', '^(Alpha|Gamma)$', ['b']],
            'year at least' => ['year', 'gte', '2000', ['b', 'c']],
            'year at most' => ['year', 'lte', '2000', ['a', 'b']],
            'year is' => ['year', 'equal', '1990', ['a']],
            'year is not' => ['year', 'ne', '2000', ['a', 'c']],
            'year after' => ['year', 'gt', '2000', ['c']],
            'year before' => ['year', 'lt', '2000', ['a']],
            'original year at least falls back to the year' => ['original_year', 'gte', '2000', ['b', 'c']],
            'original year before' => ['original_year', 'lt', '1990', ['a']],
            'original year is uses the year when none is set' => ['original_year', 'equal', '2000', ['b']],
            'time in minutes at least' => ['time', 'gte', '20', ['b', 'c']],
            'time in minutes before' => ['time', 'lt', '20', ['a']],
            'time in minutes is' => ['time', 'equal', '30', ['c']],
            'release type is' => ['release_type', 'equal', 'single', ['b']],
            'release type contains' => ['release_type', 'contain', 'e', ['b', 'c']],
            'release type does not contain' => ['release_type', 'notcontain', 'e', ['a']],
            'release status starts with' => ['release_status', 'start', 'off', ['a', 'b']],
            'release status is not' => ['release_status', 'not equal', 'official', ['c']],
            'version ends with' => ['version', 'end', 'edition', ['a', 'c']],
            'barcode is' => ['barcode', 'equal', '0002', ['b']],
            'barcode matches a pattern' => ['barcode', 'regexp', '^000[13]$', ['a', 'c']],
            'catalog number contains' => ['catalog_number', 'contain', 'CAT-2', ['b']],
            'catalog number is not' => ['catalog_number', 'not equal', 'CAT-2', ['a', 'c']],
            'disk count at least' => ['disk_count', 'gte', '2', ['b', 'c']],
            'disk count is' => ['disk_count', 'equal', '1', ['a']],
            'song count after' => ['song_count', 'gt', '5', ['b', 'c']],
            'song count at most' => ['song_count', 'lte', '10', ['a', 'b']],
            'played times at least' => ['played_times', 'gte', '3', ['b', 'c']],
            'played times is none' => ['played_times', 'equal', '0', ['a']],
            'skipped times after' => ['skipped_times', 'gt', '0', ['b', 'c']],
            'skipped times is' => ['skipped_times', 'equal', '2', ['c']],
            'played or skipped times at least' => ['played_or_skipped_times', 'gte', '4', ['b', 'c']],
            'played or skipped times before' => ['played_or_skipped_times', 'lt', '4', ['a']],
            'played is true' => ['played', 'true', '1', ['b', 'c']],
            'played is false' => ['played', 'false', '0', ['a']],
            'mbid is' => ['mbid', 'equal', 'mbid-b', ['b']],
            'mbid contains' => ['mbid', 'contain', 'mbid', ['a', 'b']],
            'enabled is true' => ['enabled', 'true', '1', ['a', 'b', 'c']],
            'enabled is false finds nothing as disabled albums are hidden' => ['enabled', 'false', '0', []],
            'has an image' => ['has_image', 'true', '1', ['a', 'b']],
            'has no image' => ['has_image', 'false', '0', ['c']],
            'image width at least' => ['image_width', 'gte', '500', ['a']],
            'image width before' => ['image_width', 'lt', '500', ['b']],
            'image height is' => ['image_height', 'equal', '300', ['b']],
            'song added after' => ['added', 'gt', '2020-06-01', ['b', 'c']],
            'song added before' => ['added', 'lt', '2020-06-01', ['a']],
            'song updated after' => ['updated', 'gt', '2021-06-01', ['a', 'c']],
            'song updated before' => ['updated', 'lt', '2021-06-01', ['b']],
            'added within the last days' => ['days_added', 'gt', '5', ['a']],
            'added more than days ago' => ['days_added', 'lt', '5', ['b', 'c']],
            'not added more than days ago' => ['days_added', 'notlt', '5', ['a']],
            'not added within the last days' => ['days_added', 'notgt', '5', ['b', 'c']],
            'updated within the last days' => ['days_updated', 'gt', '5', ['a']],
            'updated more than days ago' => ['days_updated', 'lt', '5', ['b', 'c']],
        ];
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $now     = time();

        $rows = [
            'a' => ['name' => 'Alpha', 'prefix' => 'The', 'year' => 1990, 'original_year' => 1985, 'time' => 600, 'release_type' => 'album', 'release_status' => 'official', 'version' => 'Deluxe edition', 'barcode' => '0001', 'catalog_number' => 'CAT-1', 'disk_count' => 1, 'song_count' => 5, 'total_count' => 0, 'total_skip' => 0, 'mbid' => 'mbid-a', 'enabled' => 1, 'addition_time' => $now - self::DAY, 'song_added' => strtotime('2020-01-01'), 'song_updated' => $now - self::DAY, 'image' => 600],
            'b' => ['name' => 'Beta', 'year' => 2000, 'original_year' => null, 'time' => 1200, 'release_type' => 'single', 'release_status' => 'official', 'version' => 'Remaster', 'barcode' => '0002', 'catalog_number' => 'CAT-2', 'disk_count' => 2, 'song_count' => 10, 'total_count' => 3, 'total_skip' => 1, 'mbid' => 'mbid-b', 'enabled' => 1, 'addition_time' => $now - 10 * self::DAY, 'song_added' => strtotime('2021-01-01'), 'song_updated' => strtotime('2021-01-01'), 'image' => 300],
            'd' => ['name' => 'Delta', 'year' => 2020, 'original_year' => 2020, 'time' => 2400, 'release_type' => 'live', 'release_status' => 'promotion', 'version' => 'Hidden', 'barcode' => '0004', 'catalog_number' => 'CAT-4', 'disk_count' => 4, 'song_count' => 20, 'total_count' => 9, 'total_skip' => 3, 'mbid' => 'mbid-d', 'enabled' => 0, 'addition_time' => $now - 200 * self::DAY, 'song_added' => strtotime('2023-01-01'), 'song_updated' => strtotime('2023-01-01'), 'image' => 100],
            'c' => ['name' => 'Gamma', 'year' => 2010, 'original_year' => 2005, 'time' => 1800, 'release_type' => 'ep', 'release_status' => 'bootleg', 'version' => 'Anniversary edition', 'barcode' => '0003', 'catalog_number' => 'CAT-3', 'disk_count' => 3, 'song_count' => 15, 'total_count' => 7, 'total_skip' => 2, 'mbid' => null, 'enabled' => 1, 'addition_time' => $now - 100 * self::DAY, 'song_added' => strtotime('2022-01-01'), 'song_updated' => strtotime('2022-01-01'), 'image' => 0],
        ];
        foreach ($rows as $label => $row) {
            $artist = self::insert('artist', ['name' => 'Artist ' . $label]);
            $album  = self::insert('album', [
                'name' => $row['name'],
                'prefix' => $row['prefix'] ?? null,
                'album_artist' => $artist,
                'catalog' => $catalog,
                'year' => $row['year'],
                'original_year' => $row['original_year'],
                'time' => $row['time'],
                'release_type' => $row['release_type'],
                'release_status' => $row['release_status'],
                'version' => $row['version'],
                'barcode' => $row['barcode'],
                'catalog_number' => $row['catalog_number'],
                'disk_count' => $row['disk_count'],
                'song_count' => $row['song_count'],
                'total_count' => $row['total_count'],
                'total_skip' => $row['total_skip'],
                'mbid' => $row['mbid'],
                'enabled' => $row['enabled'],
                'addition_time' => $row['addition_time'],
            ]);
            self::insert('song', ['file' => '/' . $label . '.mp3', 'catalog' => $catalog, 'album' => $album, 'artist' => $artist, 'title' => $label, 'enabled' => 1, 'addition_time' => $row['song_added'], 'update_time' => $row['song_updated']]);
            if ($row['image'] > 0) {
                self::insert('image', ['object_id' => $album, 'object_type' => 'album', 'size' => 'original', 'width' => $row['image'], 'height' => $row['image'], 'kind' => 'default', 'image' => 'x']);
            }

            if ($row['total_count'] > 0 && $row['enabled'] === 1) {
                self::insert('object_count', ['object_type' => 'album', 'object_id' => $album, 'count_type' => 'stream', 'date' => time(), 'user' => 1]);
            }

            self::$albums[$label] = $album;
        }
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('rules')]
    public function testRuleReturnsExactlyTheExpectedAlbums(string $rule, string $operator, string $input, array $expected): void
    {
        $got = array_values(array_unique($this->search('album', $rule, $operator, $input)));

        self::assertEqualsCanonicalizing(
            array_map(static fn(string $label): int => self::$albums[$label], $expected),
            $got
        );
    }
}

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
 * The artist rules that read a plain `artist` column, an image or a play: three artists and a disabled one.
 */
class ArtistColumnRuleDatabaseTest extends SearchDatabaseTestCase
{
    private const int DAY = 86400;

    /** @var array<string, int> artist ids by label */
    private static array $artists = [];

    /**
     * @return array<string, array{string, string, string, string[]}> rule, operator, input, expected labels
     */
    public static function rules(): array
    {
        return [
            'title contains' => ['title', 'contain', 'eth', ['b']],
            'title also reads the prefix' => ['title', 'equal', 'The Alpha', ['a']],
            'title is not' => ['title', 'not equal', 'Alpha', ['b', 'c']],
            'title does not match a pattern' => ['title', 'notregexp', '^(Alpha|Gamma)$', ['b']],
            'summary contains' => ['summary', 'contain', 'jazz', ['a']],
            'summary does not contain' => ['summary', 'notcontain', 'jazz', ['b', 'c']],
            'year formed at least' => ['yearformed', 'gte', '1990', ['b', 'c']],
            'year formed before' => ['yearformed', 'lt', '1990', ['a']],
            'place formed is' => ['placeformed', 'equal', 'Paris', ['b']],
            'place formed is not' => ['placeformed', 'not equal', 'Paris', ['a', 'c']],
            'time in minutes at least' => ['time', 'gte', '20', ['b', 'c']],
            'time in minutes before' => ['time', 'lt', '20', ['a']],
            'album count at least' => ['album_count', 'gte', '2', ['b', 'c']],
            'album count is' => ['album_count', 'equal', '1', ['a']],
            'song count after' => ['song_count', 'gt', '5', ['b', 'c']],
            'song count at most' => ['song_count', 'lte', '5', ['a']],
            'id is' => ['id', 'equal', '@b', ['b']],
            'played is true' => ['played', 'true', '1', ['b']],
            'played is false' => ['played', 'false', '0', ['a', 'c']],
            'enabled is true' => ['enabled', 'true', '1', ['a', 'b', 'c']],
            'enabled is false finds nothing as disabled artists are hidden' => ['enabled', 'false', '0', []],
            'has an image' => ['has_image', 'true', '1', ['a', 'b']],
            'has no image' => ['has_image', 'false', '0', ['c']],
            'image width at least' => ['image_width', 'gte', '500', ['a']],
            'image height before' => ['image_height', 'lt', '500', ['b']],
            'added within the last days' => ['days_added', 'gt', '5', ['a']],
            'added more than days ago' => ['days_added', 'lt', '5', ['b', 'c']],
            'mbid is' => ['mbid', 'equal', 'mbid-b', ['b']],
            'mbid is empty' => ['mbid', 'equal', '', ['c']],
        ];
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $now  = time();
        $rows = [
            'a' => ['name' => 'Alpha', 'prefix' => 'The', 'summary' => 'A jazz band', 'yearformed' => 1980, 'placeformed' => 'London', 'time' => 600, 'album_count' => 1, 'song_count' => 5, 'added' => $now - self::DAY, 'mbid' => 'mbid-a', 'image' => 600],
            'b' => ['name' => 'Beth', 'prefix' => null, 'summary' => 'A rock band', 'yearformed' => 1990, 'placeformed' => 'Paris', 'time' => 1200, 'album_count' => 2, 'song_count' => 10, 'added' => $now - 10 * self::DAY, 'mbid' => 'mbid-b', 'image' => 300],
            'c' => ['name' => 'Gamma', 'prefix' => null, 'summary' => '', 'yearformed' => 2000, 'placeformed' => 'Rome', 'time' => 1800, 'album_count' => 3, 'song_count' => 15, 'added' => $now - 100 * self::DAY, 'mbid' => null, 'image' => 0],
        ];

        foreach ($rows as $label => $row) {
            $artist = self::insert('artist', [
                'name' => $row['name'],
                'prefix' => $row['prefix'],
                'summary' => $row['summary'],
                'yearformed' => $row['yearformed'],
                'placeformed' => $row['placeformed'],
                'time' => $row['time'],
                'album_count' => $row['album_count'],
                'album_disk_count' => $row['album_count'],
                'song_count' => $row['song_count'],
                'addition_time' => $row['added'],
                'mbid' => $row['mbid'],
                'enabled' => 1,
            ]);
            if ($row['image'] > 0) {
                self::insert('image', ['object_id' => $artist, 'object_type' => 'artist', 'size' => 'original', 'width' => $row['image'], 'height' => $row['image'], 'kind' => 'default', 'image' => 'x']);
            }

            self::$artists[$label] = $artist;
        }

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $album   = self::insert('album', ['name' => 'Album b', 'album_artist' => self::$artists['b'], 'catalog' => $catalog, 'enabled' => 1]);
        $song    = self::insert('song', ['file' => '/b.mp3', 'catalog' => $catalog, 'album' => $album, 'artist' => self::$artists['b'], 'title' => 'b', 'enabled' => 1]);
        self::insert('artist_map', ['artist_id' => self::$artists['b'], 'object_id' => $song, 'object_type' => 'song']);
        self::insert('object_count', ['object_type' => 'song', 'object_id' => $song, 'count_type' => 'stream', 'date' => $now, 'user' => 1]);
        self::insert('artist', ['name' => 'Delta', 'enabled' => 0, 'addition_time' => $now]);
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('rules')]
    public function testRuleReturnsExactlyTheExpectedArtists(string $rule, string $operator, string $input, array $expected): void
    {
        if (str_starts_with($input, '@')) {
            $input = (string) self::$artists[substr($input, 1)];
        }

        $got = array_values(array_unique($this->search('artist', $rule, $operator, $input)));

        self::assertEqualsCanonicalizing(
            array_map(static fn(string $label): int => self::$artists[$label], $expected),
            $got
        );
    }
}

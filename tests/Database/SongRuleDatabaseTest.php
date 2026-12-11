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
 * The `song_data` text rules and the per-user rating rules; an unrated song counts as a rating of 0.
 */
class SongRuleDatabaseTest extends SearchDatabaseTestCase
{
    /** the user the search runs as */
    private const int USER = 2;

    /** @var array<string, int> song ids by label */
    private static array $songs = [];

    /**
     * @return array<string, array{string, string, string, string[]}> rule, operator, input, expected labels
     */
    public static function ratingRules(): array
    {
        return [
            'rated at least 4' => ['myrating', 'gte', '4', ['r5', 'r4']],
            'rated at least 0 is everything' => ['myrating', 'gte', '0', ['r5', 'r4', 'r2', 'unrated', 'others']],
            'rated exactly 2' => ['myrating', 'equal', '2', ['r2']],
            'rated more than 2' => ['myrating', 'gt', '2', ['r5', 'r4']],
            'rated at most 2 counts the unrated' => ['myrating', 'lte', '2', ['r2', 'unrated', 'others']],
            'rated less than 4 counts the unrated' => ['myrating', 'lt', '4', ['r2', 'unrated', 'others']],
            'not rated 4 counts the unrated' => ['myrating', 'ne', '4', ['r5', 'r2', 'unrated', 'others']],
            'artist rated at least 4' => ['artistrating', 'gte', '4', ['r5', 'r4']],
            'album rated at least 4' => ['albumrating', 'gte', '4', ['r5', 'r4']],
            'album rated at most 2 counts the unrated' => ['albumrating', 'lte', '2', ['r2', 'unrated', 'others']],
            'album not rated 0 is every rated album' => ['albumrating', 'ne', '0', ['r5', 'r4', 'r2']],
            'artist rated at most 2 counts the unrated' => ['artistrating', 'lte', '2', ['r2', 'unrated', 'others']],
        ];
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);

        $text = [
            'both' => ['comment' => 'Studio take', 'label' => 'Studio Records'],
            'comment' => ['comment' => 'Studio take'],
            'live' => ['comment' => 'live at the hall'],
            'label' => ['label' => 'Other Records'],
            'lyrics' => ['lyrics' => 'hello darkness'],
            'nodata' => null,
        ];
        foreach ($text as $label => $data) {
            $song = self::song($catalog, $label);
            if ($data !== null) {
                self::insert('song_data', ['song_id' => $song] + $data);
            }

            self::$songs[$label] = $song;
        }

        // every rated song has its own artist and album, rated the same, so they follow `myrating`
        foreach (['r5' => 5, 'r4' => 4, 'r2' => 2, 'unrated' => null, 'others' => null] as $label => $stars) {
            $song   = self::song($catalog, $label);
            $artist = (int) self::$pdo->query('SELECT `artist` FROM `song` WHERE `id` = ' . $song)->fetchColumn();
            $album  = (int) self::$pdo->query('SELECT `album` FROM `song` WHERE `id` = ' . $song)->fetchColumn();
            if ($stars !== null) {
                self::insert('rating', ['user' => self::USER, 'object_type' => 'song', 'object_id' => $song, 'rating' => $stars, 'date' => 1]);
                self::insert('rating', ['user' => self::USER, 'object_type' => 'artist', 'object_id' => $artist, 'rating' => $stars, 'date' => 1]);
                self::insert('rating', ['user' => self::USER, 'object_type' => 'album', 'object_id' => $album, 'rating' => $stars, 'date' => 1]);
            }

            // another user's rating must never count for this one
            if ($label === 'others') {
                self::insert('rating', ['user' => 99, 'object_type' => 'song', 'object_id' => $song, 'rating' => 5, 'date' => 1]);
                self::insert('rating', ['user' => 99, 'object_type' => 'artist', 'object_id' => $artist, 'rating' => 5, 'date' => 1]);
                self::insert('rating', ['user' => 99, 'object_type' => 'album', 'object_id' => $album, 'rating' => 5, 'date' => 1]);
            }

            self::$songs[$label] = $song;
        }
    }

    /**
     * @return array<string, array{string, string, string, string[]}> rule, operator, input, expected labels
     */
    public static function textRules(): array
    {
        return [
            'comment contains' => ['comment', 'contain', 'studio', ['both', 'comment']],
            'comment is' => ['comment', 'equal', 'Studio take', ['both', 'comment']],
            'comment regexp' => ['comment', 'regexp', '^live', ['live']],
            'comment does not contain' => ['comment', 'notcontain', 'studio', ['live', 'label', 'lyrics', 'nodata', 'r5', 'r4', 'r2', 'unrated', 'others']],
            'comment contains nothing means no comment' => ['comment', 'contain', '', ['label', 'lyrics', 'nodata', 'r5', 'r4', 'r2', 'unrated', 'others']],
            'comment does not contain nothing means has a comment' => ['comment', 'notcontain', '', ['both', 'comment', 'live']],
            'label contains' => ['label', 'contain', 'records', ['both', 'label']],
            'label is' => ['label', 'equal', 'Studio Records', ['both']],
            'lyrics contains' => ['lyrics', 'contain', 'hello', ['lyrics']],
            'lyrics matches nothing' => ['lyrics', 'contain', 'zzzz', []],
        ];
    }

    private static function song(int $catalog, string $label): int
    {
        $artist = self::insert('artist', ['name' => 'Artist ' . $label]);
        $album  = self::insert('album', ['name' => 'Album ' . $label, 'album_artist' => $artist, 'catalog' => $catalog]);

        return self::insert('song', ['file' => '/' . $label . '.mp3', 'catalog' => $catalog, 'album' => $album, 'artist' => $artist, 'title' => $label, 'enabled' => 1]);
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('ratingRules')]
    public function testRatingRulesReturnExactlyTheExpectedSongs(string $rule, string $operator, string $input, array $expected): void
    {
        $got = $this->search('song', $rule, $operator, $input);

        $this->assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$songs[$label], $expected), array_values(array_intersect($got, array_map(static fn(string $label): int => self::$songs[$label], ['r5', 'r4', 'r2', 'unrated', 'others']))));
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('textRules')]
    public function testTextRulesReturnExactlyTheExpectedSongs(string $rule, string $operator, string $input, array $expected): void
    {
        $got = $this->search('song', $rule, $operator, $input);

        $this->assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$songs[$label], $expected), $got);
    }
}

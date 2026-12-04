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
 * `no_genre` ignores hidden genres, `genre_count_album` follows the album count of a visible genre, and `songrating`
 * reads the searching user's ratings of the songs under an item, an unrated one counting as 0.
 */
class GenreAndSongRatingRuleDatabaseTest extends SearchDatabaseTestCase
{
    /** @var array<string, int> the album count stored on each genre */
    private const array GENRE_ALBUMS = ['small' => 1, 'large' => 3, 'secret' => 9];
    /**
     * @var array<string, array{genres: list<string>, rating: ?int}> the genres every level carries, and the user's rating of the song
     */
    private const array ITEMS = [
        'one' => ['genres' => ['small'], 'rating' => 5],
        'two' => ['genres' => ['large'], 'rating' => 3],
        'both' => ['genres' => ['small', 'large'], 'rating' => 1],
        'hidden' => ['genres' => ['secret'], 'rating' => null],
        'bare' => ['genres' => [], 'rating' => null],
    ];

    /** @var array<string, array<string, int>> ids by type and label */
    private static array $ids = [];

    /**
     * @return array<string, array{string, string, string, string, list<string>}> type, rule, operator, input, expected labels
     */
    public static function genreCases(): array
    {
        $cases = [];
        foreach (['song', 'album', 'album_disk', 'artist'] as $type) {
            $cases[$type . ' no_genre'] = [$type, 'no_genre', 'true', '1', ['hidden', 'bare']];
            foreach ([['equal', 1], ['equal', 9], ['gt', 1], ['lt', 3], ['gte', 3], ['ne', 3]] as [$operator, $value]) {
                $labels = [];
                foreach (self::ITEMS as $label => $item) {
                    foreach ($item['genres'] as $genre) {
                        $count = self::GENRE_ALBUMS[$genre];
                        if ($genre !== 'secret' && self::compare($count, $operator, $value)) {
                            $labels[] = $label;
                            break;
                        }
                    }
                }

                $cases[sprintf('%s genre_count_album %s %d', $type, $operator, $value)] = [$type, 'genre_count_album', $operator, (string) $value, $labels];
            }
        }

        return $cases;
    }

    /**
     * @return array<string, array{string, string, string, list<string>}> type, operator, input, expected labels
     */
    public static function ratingCases(): array
    {
        $cases = [];
        foreach (['album', 'album_disk', 'artist'] as $type) {
            foreach ([['gte', 3], ['equal', 1], ['gt', 4], ['lte', 3], ['lt', 3], ['gte', 0], ['equal', 0]] as [$operator, $value]) {
                $labels = [];
                foreach (self::ITEMS as $label => $item) {
                    $rating = $item['rating'] ?? 0;
                    if (self::compare($rating, $operator, $value)) {
                        $labels[] = $label;
                    }
                }

                $cases[sprintf('%s songrating %s %d', $type, $operator, $value)] = [$type, $operator, (string) $value, $labels];
            }
        }

        return $cases;
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $tags    = [];
        foreach (self::GENRE_ALBUMS as $name => $albums) {
            $tags[$name] = self::insert('tag', ['name' => $name, 'is_hidden' => ($name === 'secret') ? 1 : 0, 'album' => $albums]);
        }

        foreach (self::ITEMS as $label => $item) {
            $artist = self::insert('artist', ['name' => $label]);
            $album  = self::insert('album', ['name' => $label, 'album_artist' => $artist, 'catalog' => $catalog]);
            $disk   = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => $catalog]);
            $song   = self::insert('song', ['file' => '/' . $label . '.mp3', 'catalog' => $catalog, 'album' => $album, 'album_disk' => $disk, 'artist' => $artist, 'title' => $label, 'enabled' => 1]);
            self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $song, 'object_type' => 'song']);
            self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $album, 'object_type' => 'album']);
            self::insert('album_map', ['album_id' => $album, 'object_id' => $artist, 'object_type' => 'album']);
            self::insert('album_map', ['album_id' => $album, 'object_id' => $artist, 'object_type' => 'song']);
            self::$ids['song'][$label]       = $song;
            self::$ids['album'][$label]      = $album;
            self::$ids['album_disk'][$label] = $disk;
            self::$ids['artist'][$label]     = $artist;
            foreach ($item['genres'] as $genre) {
                foreach (['song' => $song, 'album' => $album, 'artist' => $artist] as $type => $id) {
                    self::insert('tag_map', ['tag_id' => $tags[$genre], 'object_id' => $id, 'object_type' => $type, 'user' => 1]);
                }
            }

            if ($item['rating'] !== null) {
                self::insert('rating', ['user' => 2, 'object_type' => 'song', 'object_id' => $song, 'rating' => $item['rating']]);
            }
        }

        // another user's rating must not count
        self::insert('rating', ['user' => 99, 'object_type' => 'song', 'object_id' => self::$ids['song']['bare'], 'rating' => 5]);
    }

    private static function compare(int $actual, string $operator, int $value): bool
    {
        return match ($operator) {
            'gt' => $actual > $value,
            'gte' => $actual >= $value,
            'lt' => $actual < $value,
            'lte' => $actual <= $value,
            'equal' => $actual === $value,
            default => $actual !== $value,
        };
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('genreCases')]
    public function testGenreRules(string $type, string $rule, string $operator, string $input, array $expected): void
    {
        $got = $this->search($type, $rule, $operator, $input);

        self::assertSame(count($got), count(array_unique($got)), 'an item is listed once');
        $this->assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$ids[$type][$label], $expected), $got);
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('ratingCases')]
    public function testSongRatingRule(string $type, string $operator, string $input, array $expected): void
    {
        $got = $this->search($type, 'songrating', $operator, $input);

        self::assertSame(count($got), count(array_unique($got)), 'an item is listed once');
        $this->assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$ids[$type][$label], $expected), $got);
    }
}

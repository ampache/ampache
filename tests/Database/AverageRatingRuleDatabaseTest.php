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
 * The `rating` rule reads the stored average, rounded, so a rating of 3.5 counts as 4 and an unrated item as 0.
 */
class AverageRatingRuleDatabaseTest extends SearchDatabaseTestCase
{
    /** @var array<string, list<int>> the ratings each song has been given by different users */
    private const array SONGS = [
        'five' => [5, 5],
        'half' => [3, 4],
        'low' => [2],
        'unrated' => [],
    ];

    /** @var array<string, array<string, int>> */
    private static array $ids = [];

    /**
     * @return array<string, array{string, string, list<string>}>
     */
    public static function cases(): array
    {
        return [
            'four or more' => ['gte', '4', ['five', 'half']],
            'exactly five' => ['equal', '5', ['five']],
            'below three' => ['lt', '3', ['low', 'unrated']],
            'unrated counts as zero' => ['equal', '0', ['unrated']],
        ];
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        foreach (self::SONGS as $label => $ratings) {
            $artist                    = self::insert('artist', ['name' => $label]);
            $album                     = self::insert('album', ['name' => $label, 'album_artist' => $artist, 'catalog' => $catalog]);
            $song                      = self::insert('song', ['file' => '/' . $label . '.mp3', 'catalog' => $catalog, 'album' => $album, 'artist' => $artist, 'title' => $label, 'enabled' => 1]);
            self::$ids['song'][$label] = $song;
            foreach ($ratings as $user => $rating) {
                self::insert('rating', ['user' => $user + 2, 'object_type' => 'song', 'object_id' => $song, 'rating' => $rating]);
            }

            if ($ratings !== []) {
                self::insert('rating_average', ['object_type' => 'song', 'object_id' => $song, 'average' => array_sum($ratings) / count($ratings), 'latest' => time(), 'voters' => count($ratings)]);
            }
        }

        // a podcast sharing a song's id must not lend its rating to an episode of that id
        $podcast                            = self::insert('podcast', ['title' => 'show', 'feed' => 'http://example.com/show', 'catalog' => $catalog]);
        $episode                            = self::insert('podcast_episode', ['title' => 'ep', 'file' => '/ep', 'podcast' => $podcast, 'catalog' => $catalog, 'guid' => 'ep', 'state' => 'completed']);
        self::$ids['podcast_episode']['ep'] = $episode;
        self::insert('rating', ['user' => 2, 'object_type' => 'podcast', 'object_id' => $episode, 'rating' => 5]);
        self::insert('rating_average', ['object_type' => 'podcast', 'object_id' => $episode, 'average' => 5, 'latest' => time(), 'voters' => 1]);
    }

    public function testAnEpisodeDoesNotTakeThePodcastsRating(): void
    {
        self::assertSame([], $this->search('podcast_episode', 'rating', 'gte', '4'));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('cases')]
    public function testTheSongRatingRule(string $operator, string $input, array $expected): void
    {
        $got = $this->search('song', 'rating', $operator, $input);

        self::assertSame(count($got), count(array_unique($got)), 'a song is listed once');
        $this->assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$ids['song'][$label], $expected), $got);
    }
}

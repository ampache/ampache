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
 * The podcast and episode favorite and rating rules read the searching user's own flags and ratings, of the item
 * itself or of the podcast it belongs to or the episodes under it, and list an item once.
 */
class PodcastFlagRatingRuleDatabaseTest extends SearchDatabaseTestCase
{
    /**
     * @var array<string, array{flag: bool, rating: ?int, episodes: array<string, array{flag: bool, rating: ?int}>}>
     */
    private const array PODCASTS = [
        'loved' => ['flag' => true, 'rating' => 5, 'episodes' => ['l1' => ['flag' => true, 'rating' => null], 'l2' => ['flag' => false, 'rating' => null]]],
        'liked' => ['flag' => false, 'rating' => 3, 'episodes' => ['k1' => ['flag' => true, 'rating' => 2], 'k2' => ['flag' => false, 'rating' => 5]]],
        'plain' => ['flag' => false, 'rating' => null, 'episodes' => ['p1' => ['flag' => false, 'rating' => null]]],
    ];

    /** @var array<string, array<string, int>> ids by type and label */
    private static array $ids = [];

    /**
     * @return array<string, array{string, string, string, string, list<string>}> type, rule, operator, input, expected labels
     */
    public static function cases(): array
    {
        return [
            'podcast flagged podcast' => ['podcast', 'my_flagged_podcast', 'true', '1', ['loved']],
            'podcast not flagged podcast' => ['podcast', 'my_flagged_podcast', 'false', '0', ['liked', 'plain']],
            'podcast flagged episode' => ['podcast', 'my_flagged_podcast_episode', 'true', '1', ['loved', 'liked']],
            'podcast no flagged episode' => ['podcast', 'my_flagged_podcast_episode', 'false', '0', ['plain']],
            'podcast rating' => ['podcast', 'podcastrating', 'gte', '3', ['loved', 'liked']],
            'podcast episode rating' => ['podcast', 'podcast_episoderating', 'equal', '5', ['liked']],
            'episode flagged podcast' => ['podcast_episode', 'my_flagged_podcast', 'true', '1', ['l1', 'l2']],
            'episode not flagged podcast' => ['podcast_episode', 'my_flagged_podcast', 'false', '0', ['k1', 'k2', 'p1']],
            'episode flagged episode' => ['podcast_episode', 'my_flagged_podcast_episode', 'true', '1', ['l1', 'k1']],
            'episode not flagged episode' => ['podcast_episode', 'my_flagged_podcast_episode', 'false', '0', ['l2', 'k2', 'p1']],
            'episode podcast rating' => ['podcast_episode', 'podcastrating', 'gte', '3', ['l1', 'l2', 'k1', 'k2']],
            'episode rating' => ['podcast_episode', 'podcast_episoderating', 'gte', '3', ['k2']],
        ];
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        foreach (self::PODCASTS as $label => $data) {
            $podcast                      = self::insert('podcast', ['title' => $label, 'feed' => 'http://example.com/' . $label, 'catalog' => $catalog]);
            self::$ids['podcast'][$label] = $podcast;
            self::mark('podcast', $podcast, $data['flag'], $data['rating']);
            foreach ($data['episodes'] as $name => $episodeData) {
                $episode                             = self::insert('podcast_episode', ['title' => $name, 'file' => '/' . $name, 'podcast' => $podcast, 'catalog' => $catalog, 'guid' => $name, 'state' => 'completed']);
                self::$ids['podcast_episode'][$name] = $episode;
                self::mark('podcast_episode', $episode, $episodeData['flag'], $episodeData['rating']);
            }
        }

        // another user's flag and rating must not count
        self::insert('user_flag', ['user' => 99, 'object_id' => self::$ids['podcast']['plain'], 'object_type' => 'podcast', 'date' => time()]);
        self::insert('rating', ['user' => 99, 'object_type' => 'podcast', 'object_id' => self::$ids['podcast']['plain'], 'rating' => 5]);
    }

    private static function mark(string $type, int $id, bool $flag, ?int $rating): void
    {
        if ($flag) {
            self::insert('user_flag', ['user' => 2, 'object_id' => $id, 'object_type' => $type, 'date' => time()]);
        }

        if ($rating !== null) {
            self::insert('rating', ['user' => 2, 'object_type' => $type, 'object_id' => $id, 'rating' => $rating]);
        }
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('cases')]
    public function testTheRule(string $type, string $rule, string $operator, string $input, array $expected): void
    {
        $got = $this->search($type, $rule, $operator, $input);

        self::assertSame(count($got), count(array_unique($got)), 'an item is listed once');
        $this->assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$ids[$type][$label], $expected), $got);
    }
}

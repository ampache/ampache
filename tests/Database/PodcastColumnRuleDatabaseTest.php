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
 * The podcast and podcast episode rules that read a plain column or a date: two podcasts, three episodes.
 */
class PodcastColumnRuleDatabaseTest extends SearchDatabaseTestCase
{
    private const int DAY = 86400;

    /** @var array<string, int> episode ids by label */
    private static array $episodes = [];

    /** @var array<string, int> podcast ids by label */
    private static array $podcasts = [];

    /**
     * @return array<string, array{string, string, string, string[]}> rule, operator, input, expected labels
     */
    public static function episodeRules(): array
    {
        return [
            'title contains' => ['title', 'contain', 'Two', ['e2']],
            'title is not' => ['title', 'not equal', 'Episode One', ['e2', 'e3']],
            'podcast title is' => ['podcast', 'equal', 'Second', ['e3']],
            'podcast title is not' => ['podcast', 'not equal', 'Second', ['e1', 'e2']],
            'time in minutes at least' => ['time', 'gte', '20', ['e2', 'e3']],
            'time in minutes before' => ['time', 'lt', '20', ['e1']],
            'state is' => ['state', 'equal', '2', ['e1', 'e2']],
            'state is not' => ['state', 'ne', '2', ['e3']],
            'pubdate after' => ['pubdate', 'gt', '2021-06-01', ['e3']],
            'pubdate before' => ['pubdate', 'lt', '2021-06-01', ['e1', 'e2']],
            'id is' => ['id', 'equal', '@e2', ['e2']],
            'played is true' => ['played', 'true', '1', ['e2']],
            'played is false' => ['played', 'false', '0', ['e1', 'e3']],
            'file ends with' => ['file', 'end', '3.mp3', ['e3']],
            'file is not' => ['file', 'not equal', '/e1.mp3', ['e2', 'e3']],
            'played times at least' => ['played_times', 'gte', '3', ['e2', 'e3']],
            'skipped times is' => ['skipped_times', 'equal', '1', ['e2']],
            'played or skipped times at least' => ['played_or_skipped_times', 'gte', '4', ['e2', 'e3']],
            'added after' => ['added', 'gt', '2021-06-01', ['e3']],
            'added before' => ['added', 'lt', '2021-06-01', ['e1', 'e2']],
            'updated after' => ['updated', 'gt', '2021-06-01', ['e3']],
            'added within the last days' => ['days_added', 'gt', '5', ['e3']],
            'added more than days ago' => ['days_added', 'lt', '5', ['e1', 'e2']],
            'updated within the last days' => ['days_updated', 'gt', '5', ['e3']],
        ];
    }

    /**
     * @return array<string, array{string, string, string, string[]}> rule, operator, input, expected labels
     */
    public static function podcastRules(): array
    {
        return [
            'title contains' => ['title', 'contain', 'Fir', ['p1']],
            'title is not' => ['title', 'not equal', 'First', ['p2']],
            'episode count at least' => ['episode_count', 'gte', '2', ['p1']],
            'episode count is' => ['episode_count', 'equal', '1', ['p2']],
            'id is' => ['id', 'equal', '@p2', ['p2']],
            'episode state is pending' => ['state', 'equal', '1', ['p2']],
            'episode state is completed' => ['state', 'equal', '2', ['p1']],
            'episode time at least' => ['time', 'gte', '20', ['p1', 'p2']],
            'episode pubdate after' => ['pubdate', 'gt', '2021-06-01', ['p2']],
            'played is true' => ['played', 'true', '1', ['p1']],
            'added after' => ['added', 'gt', '2021-06-01', ['p2']],
            'updated before' => ['updated', 'lt', '2021-06-01', ['p1']],
            'added within the last days' => ['days_added', 'gt', '5', ['p2']],
            'updated more than days ago' => ['days_updated', 'lt', '5', ['p1']],
            'played times at least' => ['played_times', 'gte', '3', ['p1']],
            'skipped times is' => ['skipped_times', 'equal', '2', ['p2']],
        ];
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $now     = time();
        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $layout  = [
            'p1' => ['title' => 'First', 'episodes' => 2, 'count' => 4, 'skip' => 0],
            'p2' => ['title' => 'Second', 'episodes' => 1, 'count' => 1, 'skip' => 2],
        ];
        $episodes = [
            'e1' => ['p1', 'Episode One', 600, 'completed', '2021-01-01', 0, 1, 0, '2021-01-01'],
            'e2' => ['p1', 'Episode Two', 1800, 'completed', '2021-02-01', 1, 3, 1, '2021-02-01'],
            'e3' => ['p2', 'Episode Three', 1200, 'pending', null, 0, 5, 0, null],
        ];

        foreach ($layout as $label => $row) {
            self::$podcasts[$label] = self::insert('podcast', ['title' => $row['title'], 'feed' => 'http://example.com/' . $label, 'catalog' => $catalog, 'episodes' => $row['episodes'], 'total_count' => $row['count'], 'total_skip' => $row['skip']]);
        }

        foreach ($episodes as $label => [$podcast, $title, $time, $state, $pubdate, $played, $count, $skip, $date]) {
            $stamp                  = ($date === null) ? $now - self::DAY : strtotime($date);
            self::$episodes[$label] = self::insert('podcast_episode', [
                'title' => $title,
                'file' => '/' . $label . '.mp3',
                'podcast' => self::$podcasts[$podcast],
                'catalog' => $catalog,
                'guid' => $label,
                'state' => $state,
                'time' => $time,
                'pubdate' => ($pubdate === null) ? $now : strtotime($pubdate),
                'played' => $played,
                'total_count' => $count,
                'total_skip' => $skip,
                'addition_time' => $stamp,
                'update_time' => $stamp,
            ]);
        }
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('episodeRules')]
    public function testEpisodeRule(string $rule, string $operator, string $input, array $expected): void
    {
        if (str_starts_with($input, '@')) {
            $input = (string) self::$episodes[substr($input, 1)];
        }

        $got = array_values(array_unique($this->search('podcast_episode', $rule, $operator, $input)));

        self::assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$episodes[$label], $expected), $got);
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('podcastRules')]
    public function testPodcastRule(string $rule, string $operator, string $input, array $expected): void
    {
        if (str_starts_with($input, '@')) {
            $input = (string) self::$podcasts[substr($input, 1)];
        }

        $got = array_values(array_unique($this->search('podcast', $rule, $operator, $input)));

        self::assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$podcasts[$label], $expected), $got);
    }
}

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
 * "# Played by Me" on albums, album disks, artists, podcasts and episodes counts an item nobody played as 0.
 */
class LibraryPlayCountDatabaseTest extends SearchDatabaseTestCase
{
    private const int OTHER_USER = 99;

    /** @var array<string, int> streams by this user, by label */
    private const array PLAYS = ['none' => 0, 'one' => 1, 'two' => 2, 'others' => 0];
    private const int USER    = 2;

    /** @var array<string, array<string, int>> ids by search type and label */
    private static array $ids = [];

    /**
     * @return array<string, array{string, string, int}> type, operator, input
     */
    public static function counts(): array
    {
        $cases = [];
        foreach (['album', 'album_disk', 'artist', 'podcast', 'podcast_episode'] as $type) {
            foreach (['gte', 'lte', 'equal', 'ne', 'gt', 'lt'] as $operator) {
                foreach ([0, 1, 2] as $input) {
                    $cases[sprintf('%s %s %d', $type, $operator, $input)] = [$type, $operator, $input];
                }
            }
        }

        return $cases;
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function podcastSkipRules(): array
    {
        $cases = [];
        foreach (['podcast', 'podcast_episode'] as $type) {
            foreach (['myskipped_times', 'myplayed_or_skipped_times'] as $rule) {
                $cases[$type . ' ' . $rule] = [$type, $rule];
            }
        }

        return $cases;
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $date    = 0;
        foreach (self::PLAYS as $label => $plays) {
            $artist  = self::insert('artist', ['name' => $label]);
            $album   = self::insert('album', ['name' => $label, 'album_artist' => $artist, 'catalog' => $catalog]);
            $disk    = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => $catalog]);
            $podcast = self::insert('podcast', ['title' => $label, 'feed' => 'http://example.com/' . $label, 'catalog' => $catalog]);
            $episode = self::insert('podcast_episode', ['title' => $label, 'file' => '/' . $label, 'podcast' => $podcast, 'catalog' => $catalog, 'guid' => $label, 'state' => 'completed']);

            self::$ids['artist'][$label]          = $artist;
            self::$ids['album'][$label]           = $album;
            self::$ids['album_disk'][$label]      = $disk;
            self::$ids['podcast'][$label]         = $podcast;
            self::$ids['podcast_episode'][$label] = $episode;

            // an album disk is played through its album
            foreach (['artist' => $artist, 'album' => $album, 'podcast' => $podcast, 'podcast_episode' => $episode] as $type => $id) {
                for ($play = 0; $play < $plays; ++$play) {
                    self::insert('object_count', ['object_type' => $type, 'object_id' => $id, 'date' => time() - (++$date), 'user' => self::USER, 'agent' => 'test', 'count_type' => 'stream']);
                }

                if ($label === 'two') {
                    self::insert('object_count', ['object_type' => $type, 'object_id' => $id, 'date' => time() - (++$date), 'user' => self::USER, 'agent' => 'test', 'count_type' => 'skip']);
                }

                if ($label === 'others') {
                    self::insert('object_count', ['object_type' => $type, 'object_id' => $id, 'date' => time() - (++$date), 'user' => self::OTHER_USER, 'agent' => 'test', 'count_type' => 'stream']);
                }
            }
        }
    }

    #[DataProvider('counts')]
    public function testMyPlayedTimesSeesAnItemNobodyPlayed(string $type, string $operator, int $input): void
    {
        $expected = [];
        foreach (self::PLAYS as $label => $count) {
            $holds = match ($operator) {
                'gte' => $count >= $input,
                'lte' => $count <= $input,
                'equal' => $count === $input,
                'ne' => $count !== $input,
                'gt' => $count > $input,
                default => $count < $input,
            };
            if ($holds) {
                $expected[] = self::$ids[$type][$label];
            }
        }

        $got = array_values(array_unique($this->search($type, 'myplayed_times', $operator, (string) $input)));

        $this->assertEqualsCanonicalizing($expected, $got);
    }

    #[DataProvider('podcastSkipRules')]
    public function testSkipRulesCountTheSkipsOfAPodcastItem(string $type, string $rule): void
    {
        $got = array_values(array_unique($this->search($type, $rule, 'gte', '1')));

        $this->assertContains(self::$ids[$type]['two'], $got);
    }
}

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
 * The `weight_*` rules compare the weight of the item, or of any album, artist or song it is related to, and list it once.
 */
class WeightRuleDatabaseTest extends SearchDatabaseTestCase
{
    /**
     * @var array<string, array{artist: int, album: int, songs: list<int>}> the weight of each level, by item
     */
    private const array ITEMS = [
        'low' => ['artist' => 0, 'album' => 10, 'songs' => [3]],
        'mid' => ['artist' => 5, 'album' => 5, 'songs' => [5, 9]],
        'high' => ['artist' => 10, 'album' => 0, 'songs' => [7]],
    ];
    private const int VALUE = 5;

    /** @var array<string, array<string, int>> ids by type and label, a song as item-index */
    private static array $ids = [];

    /**
     * @return array<string, array{string, string, string, list<string>}> type, rule, operator, expected labels
     */
    public static function cases(): array
    {
        $rules = [
            'song' => ['weight_song', 'weight_album', 'weight_artist'],
            'album' => ['weight_song', 'weight_album', 'weight_artist'],
            'album_disk' => ['weight_song', 'weight_album', 'weight_artist'],
            'artist' => ['weight_song', 'weight_album', 'weight_artist'],
        ];
        $cases = [];
        foreach ($rules as $type => $names) {
            foreach ($names as $rule) {
                foreach (['gt', 'gte', 'lt', 'lte', 'equal', 'ne'] as $operator) {
                    $cases[sprintf('%s %s %s', $type, $rule, $operator)] = [$type, $rule, $operator, self::expected($type, $rule, $operator)];
                }
            }
        }

        return $cases;
    }

    /**
     * @return array<string, array{string, string, list<string>}> type, rule, expected labels
     */
    public static function podcastCases(): array
    {
        return [
            'podcast by podcast' => ['podcast', 'weight_podcast', ['Heavy']],
            'podcast by episode' => ['podcast', 'weight_podcast_episode', ['Heavy']],
            'episode by podcast' => ['podcast_episode', 'weight_podcast', ['a', 'b']],
            'episode by episode' => ['podcast_episode', 'weight_podcast_episode', ['a', 'b']],
        ];
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        foreach (self::ITEMS as $label => $item) {
            $artist = self::insert('artist', ['name' => $label, 'weight' => $item['artist']]);
            $album  = self::insert('album', ['name' => $label, 'album_artist' => $artist, 'catalog' => $catalog, 'weight' => $item['album']]);
            $disk   = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => $catalog, 'weight' => $item['album']]);
            self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $album, 'object_type' => 'album']);
            self::insert('album_map', ['album_id' => $album, 'object_id' => $artist, 'object_type' => 'album']);
            self::insert('album_map', ['album_id' => $album, 'object_id' => $artist, 'object_type' => 'song']);
            self::$ids['album'][$label]      = $album;
            self::$ids['album_disk'][$label] = $disk;
            self::$ids['artist'][$label]     = $artist;
            foreach ($item['songs'] as $weight) {
                $song = self::insert('song', ['file' => '/' . $label . $weight . '.mp3', 'catalog' => $catalog, 'album' => $album, 'album_disk' => $disk, 'artist' => $artist, 'title' => $label . $weight, 'enabled' => 1, 'weight' => $weight]);
                self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $song, 'object_type' => 'song']);
                self::$ids['song'][$label . $weight] = $song;
            }
        }

        $pods                 = self::insert('catalog', ['name' => 'pods', 'catalog_type' => 'local', 'enabled' => 1]);
        $heavy                = self::insert('podcast', ['title' => 'Heavy', 'feed' => 'http://example.com/h', 'catalog' => $pods, 'weight' => 8]);
        $light                = self::insert('podcast', ['title' => 'Light', 'feed' => 'http://example.com/l', 'catalog' => $pods, 'weight' => 1]);
        self::$ids['podcast'] = ['Heavy' => $heavy, 'Light' => $light];
        foreach ([['a', $heavy, 8], ['b', $heavy, 2], ['c', $light, 1]] as [$label, $podcast, $weight]) {
            self::$ids['podcast_episode'][$label] = self::insert('podcast_episode', ['title' => $label, 'file' => '/' . $label, 'podcast' => $podcast, 'catalog' => $pods, 'guid' => $label, 'state' => 'completed', 'weight' => $weight]);
        }
    }

    /**
     * @return list<string>
     */
    private static function expected(string $type, string $rule, string $operator): array
    {
        $level  = substr($rule, 7);
        $labels = [];
        foreach (self::ITEMS as $name => $item) {
            // the items of a song search are its songs, each with its own weight but the album and artist of its item
            $candidates = ($type === 'song')
                ? array_map(static fn(int $weight): array => [$name . $weight, [$level === 'song' ? $weight : $item[$level]]], $item['songs'])
                : [[$name, ($level === 'song') ? $item['songs'] : [$item[$level]]]];
            foreach ($candidates as [$label, $weights]) {
                foreach ($weights as $weight) {
                    $matches = match ($operator) {
                        'gt' => $weight > self::VALUE,
                        'gte' => $weight >= self::VALUE,
                        'lt' => $weight < self::VALUE,
                        'lte' => $weight <= self::VALUE,
                        'equal' => $weight === self::VALUE,
                        default => $weight !== self::VALUE,
                    };
                    if ($matches) {
                        $labels[] = $label;
                        break;
                    }
                }
            }
        }

        return $labels;
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('podcastCases')]
    public function testPodcastRulesCompareThePodcastOrItsEpisodes(string $type, string $rule, array $expected): void
    {
        $got = $this->search($type, $rule, 'gte', '2');

        self::assertSame(count($got), count(array_unique($got)), 'an item is listed once');
        $this->assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$ids[$type][$label], $expected), $got);
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('cases')]
    public function testTheRuleComparesTheWeightOfTheLevelItNames(string $type, string $rule, string $operator, array $expected): void
    {
        $got = $this->search($type, $rule, $operator, (string) self::VALUE);

        self::assertSame(count($got), count(array_unique($got)), 'an item is listed once');
        $this->assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$ids[$type][$label], $expected), $got);
    }
}

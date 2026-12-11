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
 * "Recently Played" is the N items played most recently: each item once, by stream, whoever played it, and an item
 * that was only skipped or downloaded is not one of them.
 */
class RecentPlayedDatabaseTest extends SearchDatabaseTestCase
{
    /**
     * @var array<string, array{last: ?int, events: list<array{0: string, 1: int, 2: int}>}> last_played, and the history rows of count type, user and days ago
     */
    private const array ITEMS = [
        'newest' => ['last' => 1, 'events' => [['stream', 1, 1], ['stream', 99, 5]]],
        'replayed' => ['last' => 2, 'events' => [['stream', 1, 2], ['stream', 1, 3], ['stream', 1, 4]]],
        'third' => ['last' => 6, 'events' => [['stream', 99, 6]]],
        'old' => ['last' => 90, 'events' => [['stream', 1, 90]]],
        'skipped' => ['last' => null, 'events' => [['skip', 1, 0], ['skip', 1, 1], ['skip', 99, 1], ['download', 1, 0]]],
        'never' => ['last' => null, 'events' => []],
    ];

    private const int NOW = 1_800_000_000;

    /** @var array<string, array<string, int>> ids by type and label */
    private static array $ids = [];

    /**
     * @return array<string, array{string, int, string[]}> type, limit, expected labels
     */
    public static function limits(): array
    {
        $cases = [];
        foreach (['song', 'album', 'album_disk', 'artist', 'podcast', 'podcast_episode'] as $type) {
            $cases[$type . ' 1']  = [$type, 1, ['newest']];
            $cases[$type . ' 2']  = [$type, 2, ['newest', 'replayed']];
            $cases[$type . ' 3']  = [$type, 3, ['newest', 'replayed', 'third']];
            $cases[$type . ' 10'] = [$type, 10, ['newest', 'replayed', 'third', 'old']];
        }

        return $cases;
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $date    = 0;
        foreach (self::ITEMS as $label => $data) {
            $last    = ($data['last'] === null) ? null : self::NOW - ($data['last'] * 86400);
            $artist  = self::insert('artist', ['name' => $label, 'last_played' => $last]);
            $album   = self::insert('album', ['name' => $label, 'album_artist' => $artist, 'catalog' => $catalog, 'last_played' => $last]);
            $disk    = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => $catalog, 'last_played' => $last]);
            $song    = self::insert('song', ['file' => '/' . $label . '.mp3', 'catalog' => $catalog, 'album' => $album, 'album_disk' => $disk, 'artist' => $artist, 'title' => $label, 'enabled' => 1, 'last_played' => $last]);
            $podcast = self::insert('podcast', ['title' => $label, 'feed' => 'http://example.com/' . $label, 'catalog' => $catalog, 'last_played' => $last]);
            $episode = self::insert('podcast_episode', ['title' => $label, 'file' => '/' . $label, 'podcast' => $podcast, 'catalog' => $catalog, 'guid' => $label, 'state' => 'completed', 'last_played' => $last]);

            $items = ['artist' => $artist, 'album' => $album, 'album_disk' => $disk, 'song' => $song, 'podcast' => $podcast, 'podcast_episode' => $episode];
            foreach ($items as $type => $id) {
                self::$ids[$type][$label] = $id;
                if ($type === 'album_disk') {
                    continue;
                }

                foreach ($data['events'] as [$countType, $user, $days]) {
                    self::insert('object_count', ['object_type' => $type, 'object_id' => $id, 'date' => self::NOW - ($days * 86400) - (++$date), 'user' => $user, 'agent' => 'test', 'count_type' => $countType]);
                }
            }
        }
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('limits')]
    public function testItIsTheMostRecentlyStreamedItemsEachOnce(string $type, int $limit, array $expected): void
    {
        $got = $this->search($type, 'recent_played', 'ply', (string) $limit);

        $this->assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$ids[$type][$label], $expected), array_values(array_unique($got)));
    }
}

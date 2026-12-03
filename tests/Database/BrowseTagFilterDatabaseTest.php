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
 * A browse filtered by several genres or moods returns the items that have all of them.
 */
class BrowseTagFilterDatabaseTest extends BrowseDatabaseTestCase
{
    /** @var array<string, array<string, int>> ids by type and label */
    private static array $ids = [];

    /** @var array<string, int> */
    private static array $moods = [];

    /** @var array<string, int> */
    private static array $tags = [];

    /**
     * @return array<string, array{string, string, string[], string[]}> type, filter, wanted names, expected labels
     */
    public static function filters(): array
    {
        $cases = [];
        foreach (['song', 'album', 'artist', 'album_disk'] as $type) {
            $cases[$type . ' one genre']                   = [$type, 'tag', ['rock'], ['both', 'rock', 'threeway']];
            $cases[$type . ' two genres']                  = [$type, 'tag', ['rock', 'pop'], ['both', 'threeway']];
            $cases[$type . ' three genres']                = [$type, 'tag', ['rock', 'pop', 'jazz'], ['threeway']];
            $cases[$type . ' genres no item has together'] = [$type, 'tag', ['rock', 'jazz', 'pop', 'metal'], []];
            $cases[$type . ' genre filter']                = [$type, 'genre', ['pop', 'jazz'], ['threeway', 'popjazz']];
            $cases[$type . ' one mood']                    = [$type, 'mood', ['happy'], ['both', 'rock', 'threeway']];
            $cases[$type . ' two moods']                   = [$type, 'mood', ['happy', 'sad'], ['both', 'threeway']];
        }

        return $cases;
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        foreach (['rock', 'pop', 'jazz', 'metal'] as $name) {
            self::$tags[$name] = self::insert('tag', ['name' => ucfirst($name), 'is_hidden' => 0]);
        }

        foreach (['happy', 'sad'] as $name) {
            self::$moods[$name] = self::insert('mood', ['name' => ucfirst($name)]);
        }

        $layout = [
            'rock' => [['rock'], ['happy']],
            'both' => [['rock', 'pop'], ['happy', 'sad']],
            'threeway' => [['rock', 'pop', 'jazz'], ['happy', 'sad']],
            'popjazz' => [['pop', 'jazz'], ['sad']],
            'none' => [[], []],
        ];
        foreach ($layout as $label => [$tags, $moods]) {
            $artist = self::insert('artist', ['name' => $label]);
            $album  = self::insert('album', ['name' => $label, 'album_artist' => $artist, 'catalog' => $catalog]);
            $disk   = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => $catalog]);
            $song   = self::insert('song', ['file' => '/' . $label . '.mp3', 'catalog' => $catalog, 'album' => $album, 'artist' => $artist, 'title' => $label, 'enabled' => 1]);

            self::$ids['song'][$label]       = $song;
            self::$ids['album'][$label]      = $album;
            self::$ids['artist'][$label]     = $artist;
            self::$ids['album_disk'][$label] = $disk;
            foreach (self::$ids as $type => $ids) {
                foreach ($tags as $tag) {
                    self::insert('tag_map', ['tag_id' => self::$tags[$tag], 'object_id' => $ids[$label], 'object_type' => $type, 'user' => 0]);
                }

                foreach ($moods as $mood) {
                    self::insert('mood_map', ['mood_id' => self::$moods[$mood], 'object_id' => $ids[$label], 'object_type' => $type, 'user' => 0]);
                }
            }
        }
    }

    /**
     * @param string[] $wanted
     * @param string[] $expected
     */
    #[DataProvider('filters')]
    public function testBrowseReturnsItemsWithEveryWantedTag(string $type, string $filter, array $wanted, array $expected): void
    {
        $lookup = ($filter === 'mood') ? self::$moods : self::$tags;
        $ids    = array_map(static fn(string $name): int => $lookup[$name], $wanted);

        $got = $this->browse($type, [$filter => $ids]);

        $this->assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$ids[$type][$label], $expected), $got);
    }
}

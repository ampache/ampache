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

use Ampache\Module\Database\Query\Browse;
use Ampache\Module\Database\Query\Query;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;

/**
 * Every filter of every browse type returns each item at most once and never an item the unfiltered browse lacks.
 */
class BrowseFilterRowsDatabaseTest extends BrowseDatabaseTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'filtering', 'catalog_type' => 'local', 'enabled' => 1]);
        $artist  = self::insert('artist', ['name' => 'Alpha']);
        $genre   = self::insert('tag', ['name' => 'Rock', 'is_hidden' => 0]);
        foreach (['One', 'Two'] as $name) {
            $album = self::insert('album', ['name' => $name, 'album_artist' => $artist, 'catalog' => $catalog, 'year' => 2000]);
            $disk  = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => $catalog]);
            self::insert('tag_map', ['tag_id' => $genre, 'object_id' => $album, 'object_type' => 'album', 'user' => 1]);
            self::insert('album_map', ['album_id' => $album, 'object_id' => $artist, 'object_type' => 'album']);
            self::insert('album_map', ['album_id' => $album, 'object_id' => $artist, 'object_type' => 'song']);
            self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $album, 'object_type' => 'album']);
            foreach ([1, 2] as $track) {
                $song = self::insert('song', ['file' => '/f' . $album . $track . '.mp3', 'catalog' => $catalog, 'album' => $album, 'album_disk' => $disk, 'artist' => $artist, 'title' => $name . $track, 'track' => $track, 'enabled' => 1]);
                self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $song, 'object_type' => 'song']);
                self::insert('tag_map', ['tag_id' => $genre, 'object_id' => $song, 'object_type' => 'song', 'user' => 1]);
            }
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function types(): array
    {
        $cases = [];
        foreach ((new ReflectionClass(Browse::class))->getReflectionConstant('BROWSE_TYPES')?->getValue() ?? [] as $type) {
            $cases[$type] = [$type];
        }

        return $cases;
    }

    #[DataProvider('types')]
    public function testNoFilterRepeatsOrInventsAnItem(string $type): void
    {
        $all      = $this->ids($type, []);
        $problems = [];
        foreach (Query::get_allowed_filters($type) as $filter) {
            foreach (($filter === 'id' && $type !== 'folder') ? [['1', '2']] : ['A', '1'] as $value) {
                $query = new Query(0, false);
                $query->set_type($type);
                if (!$query->set_filter($filter, $value)) {
                    continue;
                }

                $ids = array_map('strval', $query->get_objects());
                if (count($ids) !== count(array_unique($ids))) {
                    $problems[] = sprintf('%s repeats an item', $filter);
                }

                if (array_diff($ids, $all) !== [] && $all !== []) {
                    $problems[] = sprintf('%s returns an item the unfiltered browse lacks', $filter);
                }
            }
        }

        self::assertSame([], array_values(array_unique($problems)));
    }

    /**
     * @param array<string, mixed> $filters
     * @return list<string>
     */
    private function ids(string $type, array $filters): array
    {
        $query = new Query(0, false);
        $query->set_type($type);
        foreach ($filters as $key => $value) {
            $query->set_filter($key, $value);
        }

        return array_map('strval', $query->get_objects());
    }
}

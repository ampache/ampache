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
 * An album or album disk matches `genre_count_song` and `genre_count_artist` once, however many of its songs or artists match.
 */
class AlbumGenreCountDatabaseTest extends SearchDatabaseTestCase
{
    /** @var array<string, int> album ids by label */
    private static array $albums = [];

    /** @var array<string, int> album disk ids by label */
    private static array $disks = [];

    /**
     * @return array<string, array{string, string, string, string[]}> type, rule, operator and input as `operator input`, expected labels
     */
    public static function rules(): array
    {
        $cases = [];
        foreach (['album', 'album_disk'] as $type) {
            foreach (['genre_count_song', 'genre_count_artist'] as $rule) {
                $cases[$type . ' ' . $rule . ' gt 5']    = [$type, $rule, 'gt 5', ['common']];
                $cases[$type . ' ' . $rule . ' lt 2']    = [$type, $rule, 'lt 2', ['rare']];
                $cases[$type . ' ' . $rule . ' equal 6'] = [$type, $rule, 'equal 6', ['common']];
            }
        }

        return $cases;
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $common  = self::insert('tag', ['name' => 'Common', 'is_hidden' => 0, 'song' => 6, 'artist' => 6]);
        $rare    = self::insert('tag', ['name' => 'Rare', 'is_hidden' => 0, 'song' => 1, 'artist' => 1]);

        // "common" has two songs and two artists with the common genre, so a join would list it twice
        foreach (['common' => [$common, $common], 'rare' => [$rare], 'none' => []] as $label => $genres) {
            $artist = self::insert('artist', ['name' => 'Artist ' . $label]);
            $album  = self::insert('album', ['name' => 'Album ' . $label, 'album_artist' => $artist, 'catalog' => $catalog]);
            self::insert('album_map', ['album_id' => $album, 'object_id' => $artist, 'object_type' => 'album']);
            self::$albums[$label] = $album;
            self::$disks[$label]  = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => $catalog]);
            foreach ($genres as $index => $tag) {
                $song = self::insert('song', ['file' => '/' . $label . $index . '.mp3', 'catalog' => $catalog, 'album' => $album, 'artist' => $artist, 'title' => $label . $index, 'enabled' => 1]);
                self::insert('tag_map', ['tag_id' => $tag, 'object_id' => $song, 'object_type' => 'song', 'user' => 0]);
                $extraArtist = ($index === 0) ? $artist : self::insert('artist', ['name' => 'Second ' . $label]);
                self::insert('tag_map', ['tag_id' => $tag, 'object_id' => $extraArtist, 'object_type' => 'artist', 'user' => 0]);
                if ($index > 0) {
                    self::insert('album_map', ['album_id' => $album, 'object_id' => $extraArtist, 'object_type' => 'album']);
                }
            }
        }
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('rules')]
    public function testAnAlbumMatchesOnce(string $type, string $rule, string $operatorInput, array $expected): void
    {
        [$operator, $input] = explode(' ', $operatorInput);
        $ids                = ($type === 'album') ? self::$albums : self::$disks;

        $this->assertSame(array_map(static fn(string $label): int => $ids[$label], $expected), $this->search($type, $rule, $operator, $input));
    }
}

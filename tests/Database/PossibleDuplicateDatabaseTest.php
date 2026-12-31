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

/**
 * A possible duplicate is the first or last of several songs, or albums, sharing artist, album and title.
 */
class PossibleDuplicateDatabaseTest extends SearchDatabaseTestCase
{
    /** @var array<string, int> ids of the one song on each repeated album, by label */
    private static array $repeats = [];

    /** @var array<string, int> song ids by label */
    private static array $songs = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $artistX = self::insert('artist', ['name' => 'Artist X']);
        $artistY = self::insert('artist', ['name' => 'Artist Y']);
        $albumA  = self::insert('album', ['name' => 'Album A', 'album_artist' => $artistX, 'catalog' => $catalog]);

        $songs = [
            'first' => ['Same', $artistX], 'middle' => ['Same', $artistX], 'last' => ['Same', $artistX],
            'other artist' => ['Same', $artistY], 'unique' => ['Alone', $artistX],
            'twin one' => ['Twin', $artistX], 'twin two' => ['Twin', $artistX],
        ];
        foreach ($songs as $label => [$title, $artist]) {
            self::$songs[$label] = self::insert('song', ['file' => '/' . $label . '.mp3', 'catalog' => $catalog, 'album' => $albumA, 'artist' => $artist, 'title' => $title, 'enabled' => 1]);
            self::insert('artist_map', ['artist_id' => $artist, 'object_id' => self::$songs[$label], 'object_type' => 'song']);
        }

        // three albums share a name and year, so the first and last are possible duplicates, and a fourth differs by year
        foreach (['first' => 2000, 'middle' => 2000, 'last' => 2000, 'other year' => 2001] as $label => $year) {
            $album                 = self::insert('album', ['name' => 'Repeat', 'album_artist' => $artistY, 'year' => $year, 'catalog' => $catalog]);
            self::$repeats[$label] = self::insert('song', ['file' => '/repeat ' . $label . '.mp3', 'catalog' => $catalog, 'album' => $album, 'artist' => $artistY, 'title' => 'Track ' . $label, 'enabled' => 1]);
        }
    }

    public function testSongsOnAlbumsThatShareArtistNameAndYearAreFlagged(): void
    {
        $found = array_values(array_unique($this->search('song', 'possible_duplicate_album', 'true', '1')));

        $this->assertEqualsCanonicalizing([self::$repeats['first'], self::$repeats['last']], $found);
    }

    public function testSongsThatShareArtistAlbumAndTitleAreFlagged(): void
    {
        $found = array_values(array_unique($this->search('song', 'possible_duplicate', 'true', '1')));

        $this->assertEqualsCanonicalizing([self::$songs['first'], self::$songs['last'], self::$songs['twin one'], self::$songs['twin two']], $found);
    }
}

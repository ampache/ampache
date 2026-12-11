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
 * An item that matches through several children, two artists or two songs or two playlists, is listed once.
 */
class SearchDuplicatesDatabaseTest extends SearchDatabaseTestCase
{
    /** @var array<string, array<string, int>> ids by type and label */
    private static array $ids = [];

    /**
     * @return array<string, array{string, string, string, string}> type, rule, operator, input
     */
    public static function rules(): array
    {
        $rules = [
            'song' => [['song_artist', 'contain', 'Alpha'], ['album', 'contain', 'Disc'], ['album_artist', 'contain', 'Alpha'], ['artist_genre', 'contain', 'Rock'], ['genre', 'contain', 'Rock'], ['playlist_name', 'contain', 'Mix'], ['anywhere', 'contain', 'Alpha'], ['mbid_artist', 'contain', 'mbid-alpha']],
            'album' => [['song_artist', 'contain', 'Alpha'], ['album_artist', 'contain', 'Alpha'], ['song', 'contain', 'Track'], ['song_genre', 'contain', 'Rock'], ['playlist_name', 'contain', 'Mix'], ['file', 'contain', 'track'], ['mbid_song', 'contain', 'mbid-track'], ['mbid_artist', 'contain', 'mbid-alpha']],
            'album_disk' => [['song_artist', 'contain', 'Alpha'], ['album_artist', 'contain', 'Alpha'], ['song', 'contain', 'Track'], ['song_genre', 'contain', 'Rock'], ['playlist_name', 'contain', 'Mix'], ['file', 'contain', 'track']],
            'artist' => [['album', 'contain', 'Disc'], ['song', 'contain', 'Track'], ['song_genre', 'contain', 'Rock'], ['playlist_name', 'contain', 'Mix'], ['file', 'contain', 'track'], ['mbid_song', 'contain', 'mbid-track'], ['mbid_album', 'contain', 'album-disc']],
        ];

        $cases = [];
        foreach ($rules as $type => $list) {
            foreach ($list as [$rule, $operator, $input]) {
                $cases[sprintf('%s %s', $type, $rule)] = [$type, $rule, $operator, $input];
            }
        }

        return $cases;
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $rock    = self::insert('tag', ['name' => 'Rock', 'is_hidden' => 0]);
        $mixes   = [self::insert('playlist', ['name' => 'Mix1', 'user' => 1, 'type' => 'public', 'date' => 1, 'last_update' => 1]), self::insert('playlist', ['name' => 'Mix2', 'user' => 1, 'type' => 'public', 'date' => 1, 'last_update' => 1])];
        $artists = [];
        foreach (['AlphaOne', 'AlphaTwo'] as $name) {
            $artists[$name] = self::insert('artist', ['name' => $name, 'mbid' => 'mbid-alpha-' . strtolower($name)]);
            self::insert('tag_map', ['tag_id' => $rock, 'object_id' => $artists[$name], 'object_type' => 'artist', 'user' => 0]);
        }

        $album = self::insert('album', ['name' => 'Disc', 'album_artist' => $artists['AlphaOne'], 'catalog' => $catalog, 'mbid' => 'album-disc']);
        $disk  = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => $catalog]);
        foreach ($artists as $id) {
            self::insert('artist_map', ['artist_id' => $id, 'object_id' => $album, 'object_type' => 'album']);
            self::insert('album_map', ['album_id' => $album, 'object_id' => $id, 'object_type' => 'album']);
        }

        foreach ($artists as $id) {
            self::insert('album_map', ['album_id' => $album, 'object_id' => $id, 'object_type' => 'song']);
        }

        self::$ids = ['album' => ['Disc' => $album], 'album_disk' => ['Disc' => $disk], 'artist' => $artists, 'song' => []];
        foreach (['Track1', 'Track2'] as $title) {
            $song                      = self::insert('song', ['file' => '/track/' . $title . '.mp3', 'catalog' => $catalog, 'album' => $album, 'album_disk' => $disk, 'artist' => $artists['AlphaOne'], 'title' => $title, 'mbid' => 'mbid-' . strtolower($title), 'enabled' => 1]);
            self::$ids['song'][$title] = $song;
            self::insert('tag_map', ['tag_id' => $rock, 'object_id' => $song, 'object_type' => 'song', 'user' => 0]);
            foreach ($artists as $id) {
                self::insert('artist_map', ['artist_id' => $id, 'object_id' => $song, 'object_type' => 'song']);
            }

            foreach ($mixes as $position => $mix) {
                self::insert('playlist_data', ['playlist' => $mix, 'object_id' => $song, 'object_type' => 'song', 'track' => $position + 1]);
            }
        }
    }

    #[DataProvider('rules')]
    public function testAnItemThatMatchesThroughSeveralChildrenIsListedOnce(string $type, string $rule, string $operator, string $input): void
    {
        $got = $this->search($type, $rule, $operator, $input);

        $this->assertNotSame([], $got, 'the rule must match something');
        $this->assertSame(array_values(array_unique($got)), $got);
    }
}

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
 * The duplicate rules find repeated tracks and shared release groups, the "played by me" rules read the searching
 * user's own history of an album or artist, and `album_genre` follows the genre of a song's album.
 */
class AlbumRelatedRuleDatabaseTest extends SearchDatabaseTestCase
{
    /** @var array<string, int> */
    private static array $album = [];

    /** @var array<string, int> */
    private static array $artist = [];

    /** @var array<string, int> */
    private static array $disk = [];

    /** @var array<string, int> */
    private static array $song = [];

    /**
     * @return array<string, array{string, string, string, string, list<string>}> type, rule, operator, input, expected labels
     */
    public static function cases(): array
    {
        $cases = [];
        foreach (['album' => 'album', 'album_disk' => 'album'] as $type => $kind) {
            $cases[$type . ' duplicate_tracks']     = [$type, 'duplicate_tracks', 'true', '1', ['repeated']];
            $cases[$type . ' myplayedartist true']  = [$type, 'myplayedartist', 'true', '1', ['shared1']];
            $cases[$type . ' myplayedartist false'] = [$type, 'myplayedartist', 'false', '0', ['shared2', 'repeated', 'clean']];
        }

        $cases['album duplicate_mbid_group']      = ['album', 'duplicate_mbid_group', 'true', '1', ['shared1', 'shared2']];
        $cases['album_disk duplicate_mbid_group'] = ['album_disk', 'duplicate_mbid_group', 'true', '1', ['shared1', 'shared2']];
        $cases['song duplicate_tracks']           = ['song', 'duplicate_tracks', 'true', '1', ['repeated1']];
        $cases['song myplayedartist true']        = ['song', 'myplayedartist', 'true', '1', ['shared10']];
        $cases['song myplayedartist false']       = ['song', 'myplayedartist', 'false', '0', ['shared20', 'repeated0', 'repeated1', 'clean0', 'clean1']];
        $cases['song myplayedalbum true']         = ['song', 'myplayedalbum', 'true', '1', ['repeated0', 'repeated1']];
        $cases['song myplayedalbum false']        = ['song', 'myplayedalbum', 'false', '0', ['shared10', 'shared20', 'clean0', 'clean1']];
        $cases['song album_genre equal']          = ['song', 'album_genre', 'equal', 'rock', ['shared10']];
        $cases['song album_genre not equal']      = ['song', 'album_genre', 'not equal', 'rock', ['shared20', 'repeated0', 'repeated1', 'clean0', 'clean1']];

        return $cases;
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $rock    = self::insert('tag', ['name' => 'rock', 'is_hidden' => 0]);
        $now     = time();
        // album => artist, release group, tracks of its songs, genre
        $albums = [
            'shared1' => ['mbid' => 'group-1', 'tracks' => [1], 'genre' => 'rock'],
            'shared2' => ['mbid' => 'group-1', 'tracks' => [1], 'genre' => null],
            'repeated' => ['mbid' => null, 'tracks' => [1, 1], 'genre' => null],
            'clean' => ['mbid' => 'group-2', 'tracks' => [1, 2], 'genre' => null],
        ];
        foreach ($albums as $label => $data) {
            $artist = self::insert('artist', ['name' => $label]);
            $album  = self::insert('album', ['name' => $label, 'album_artist' => $artist, 'catalog' => $catalog, 'mbid_group' => $data['mbid']]);
            $disk   = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => $catalog]);
            self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $album, 'object_type' => 'album']);
            self::insert('album_map', ['album_id' => $album, 'object_id' => $artist, 'object_type' => 'album']);
            self::insert('album_map', ['album_id' => $album, 'object_id' => $artist, 'object_type' => 'song']);
            self::$album[$label]  = $album;
            self::$artist[$label] = $artist;
            self::$disk[$label]   = $disk;
            if ($data['genre'] !== null) {
                self::insert('tag_map', ['tag_id' => $rock, 'object_id' => $album, 'object_type' => 'album', 'user' => 1]);
            }

            foreach ($data['tracks'] as $index => $track) {
                $song = self::insert('song', ['file' => '/' . $label . $index . '.mp3', 'catalog' => $catalog, 'album' => $album, 'album_disk' => $disk, 'artist' => $artist, 'title' => $label . $index, 'track' => $track, 'disk' => 1, 'enabled' => 1]);
                self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $song, 'object_type' => 'song']);
                self::$song[$label . $index] = $song;
            }
        }

        // the user played the artist of shared1 and the album repeated; another user played the artist of shared2
        self::insert('object_count', ['object_type' => 'artist', 'object_id' => self::$artist['shared1'], 'date' => $now, 'user' => 2, 'agent' => 'test', 'count_type' => 'stream']);
        self::insert('object_count', ['object_type' => 'album', 'object_id' => self::$album['repeated'], 'date' => $now + 1, 'user' => 2, 'agent' => 'test', 'count_type' => 'stream']);
        self::insert('object_count', ['object_type' => 'artist', 'object_id' => self::$artist['shared2'], 'date' => $now + 2, 'user' => 99, 'agent' => 'test', 'count_type' => 'stream']);
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('cases')]
    public function testTheRule(string $type, string $rule, string $operator, string $input, array $expected): void
    {
        $got = $this->search($type, $rule, $operator, $input);

        $ids = match ($type) {
            'song' => self::$song,
            'album_disk' => self::$disk,
            default => self::$album,
        };
        self::assertSame(count($got), count(array_unique($got)), 'an item is listed once');
        $this->assertEqualsCanonicalizing(array_map(static fn(string $label): int => $ids[$label], $expected), $got);
    }
}

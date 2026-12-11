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
 * A negative operator must exclude every album, album disk or artist that has a match among its songs, albums, artists or playlists.
 */
class LibraryNegativeOperatorDatabaseTest extends SearchDatabaseTestCase
{
    /** @var array<string, array<string, int>> ids by search type, then label */
    private static array $ids = ['album' => [], 'album_disk' => [], 'artist' => []];

    /**
     * @return array<string, array{string, string, string, string, string[]}> type, rule, operator, input, expected labels
     */
    public static function rules(): array
    {
        $cases = [];
        // albums and disks: rock (Rocky), both (Rocky + Pop Star, a Rock and a Pop song), pop (Pop Star), empty (no songs)
        foreach (['album', 'album_disk'] as $type) {
            $cases += [
                $type . ' album artist contains' => [$type, 'album_artist', 'contain', 'rock', ['rock', 'both']],
                $type . ' album artist does not contain' => [$type, 'album_artist', 'notcontain', 'rock', ['pop', 'empty']],
                $type . ' album artist is not' => [$type, 'album_artist', 'not equal', 'Rocky', ['pop', 'empty']],
                $type . ' song artist does not contain' => [$type, 'song_artist', 'notcontain', 'rock', ['pop', 'empty']],
                $type . ' song title is not' => [$type, 'song', 'not equal', 'Rock Two', ['rock', 'pop', 'empty']],
                $type . ' song title does not contain' => [$type, 'song', 'notcontain', 'rock', ['pop', 'empty']],
                $type . ' song genre is not' => [$type, 'song_genre', 'not equal', 'Rock', ['pop', 'empty']],
                $type . ' song genre does not contain' => [$type, 'song_genre', 'notcontain', 'ock', ['pop', 'empty']],
                $type . ' playlist name does not contain' => [$type, 'playlist_name', 'notcontain', 'favorites', ['pop', 'empty']],
                $type . ' playlist name is not' => [$type, 'playlist_name', 'not equal', 'Favorites', ['pop', 'empty']],
                $type . ' song file does not contain' => [$type, 'file', 'notcontain', 'rock', ['pop', 'empty']],
                $type . ' song file is not' => [$type, 'file', 'not equal', '/Rock Two.mp3', ['rock', 'pop', 'empty']],
                $type . ' song mbid does not contain' => [$type, 'mbid_song', 'notcontain', 'rock', ['pop', 'empty']],
                $type . ' song mbid is not' => [$type, 'mbid_song', 'not equal', 'mbid-rock-two', ['rock', 'pop', 'empty']],
                $type . ' artist mbid does not contain' => [$type, 'mbid_artist', 'notcontain', 'rocky', ['pop', 'empty']],
                $type . ' artist mbid is not' => [$type, 'mbid_artist', 'not equal', 'artist-rocky', ['pop', 'empty']],
            ];
        }

        // artists: Rocky (Rock Album, Both Album), Pop Star (Both Album, Pop Album), Other (Empty Album), Quiet (nothing)
        return $cases + [
            'artist album does not contain' => ['artist', 'album', 'notcontain', 'both', ['other', 'quiet']],
            'artist album mbid does not contain' => ['artist', 'mbid_album', 'notcontain', 'both', ['other', 'quiet']],
            'artist album mbid is not' => ['artist', 'mbid_album', 'not equal', 'album-both', ['other', 'quiet']],
            'artist song file does not contain' => ['artist', 'file', 'notcontain', 'rock', ['popstar', 'other', 'quiet']],
            'artist song file is not' => ['artist', 'file', 'not equal', '/Rock Two.mp3', ['popstar', 'other', 'quiet']],
            'artist song mbid does not contain' => ['artist', 'mbid_song', 'notcontain', 'rock', ['popstar', 'other', 'quiet']],
            'artist song mbid is not' => ['artist', 'mbid_song', 'not equal', 'mbid-rock-two', ['popstar', 'other', 'quiet']],
            'artist album is not' => ['artist', 'album', 'not equal', 'Both Album', ['other', 'quiet']],
            'artist song title does not contain' => ['artist', 'song', 'notcontain', 'rock', ['popstar', 'other', 'quiet']],
            'artist song title is not' => ['artist', 'song', 'not equal', 'Rock Two', ['popstar', 'other', 'quiet']],
            'artist song genre is not' => ['artist', 'song_genre', 'not equal', 'Rock', ['popstar', 'other', 'quiet']],
            'artist song genre does not contain' => ['artist', 'song_genre', 'notcontain', 'ock', ['popstar', 'other', 'quiet']],
            // Pop Star is on Favorites through Both Album, which holds a Favorites song
            'artist playlist name does not contain' => ['artist', 'playlist_name', 'notcontain', 'favorites', ['other', 'quiet']],
            'artist playlist name is not' => ['artist', 'playlist_name', 'not equal', 'Favorites', ['other', 'quiet']],
        ];
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $rocky   = self::insert('artist', ['name' => 'Rocky', 'mbid' => 'artist-rocky']);
        $popStar = self::insert('artist', ['name' => 'Pop Star', 'mbid' => 'artist-pop']);
        $other   = self::insert('artist', ['name' => 'Other', 'mbid' => 'artist-other']);
        $quiet   = self::insert('artist', ['name' => 'Quiet', 'prefix' => 'The', 'mbid' => 'artist-quiet']);
        $rockTag = self::insert('tag', ['name' => 'Rock', 'is_hidden' => 0]);
        $popTag  = self::insert('tag', ['name' => 'Pop', 'is_hidden' => 0]);

        self::$ids['artist'] = ['rocky' => $rocky, 'popstar' => $popStar, 'other' => $other, 'quiet' => $quiet];

        // label => [album name, album artists, [song title, song artist, tag]]
        $layout = [
            'rock' => ['Rock Album', [$rocky], [['Rock Song', $rocky, $rockTag]]],
            'both' => ['Both Album', [$rocky, $popStar], [['Rock Two', $rocky, $rockTag], ['Pop Two', $popStar, $popTag]]],
            'pop' => ['Pop Album', [$popStar], [['Pop Song', $popStar, $popTag]]],
            'empty' => ['Empty Album', [$other], []],
        ];
        $songs = [];
        foreach ($layout as $label => [$name, $albumArtists, $albumSongs]) {
            $album = self::insert('album', ['name' => $name, 'album_artist' => $albumArtists[0], 'catalog' => $catalog, 'mbid' => 'album-' . $label]);
            $disk  = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => $catalog]);

            self::$ids['album'][$label]      = $album;
            self::$ids['album_disk'][$label] = $disk;
            foreach ($albumArtists as $artist) {
                self::insert('album_map', ['album_id' => $album, 'object_id' => $artist, 'object_type' => 'album']);
                self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $album, 'object_type' => 'album']);
            }

            foreach ($albumSongs as [$title, $artist, $tag]) {
                $song = self::insert('song', ['file' => '/' . $title . '.mp3', 'catalog' => $catalog, 'album' => $album, 'album_disk' => $disk, 'artist' => $artist, 'title' => $title, 'mbid' => 'mbid-' . strtolower(str_replace(' ', '-', $title)), 'enabled' => 1]);
                self::insert('album_map', ['album_id' => $album, 'object_id' => $artist, 'object_type' => 'song']);
                self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $song, 'object_type' => 'song']);
                self::insert('tag_map', ['tag_id' => $tag, 'object_id' => $song, 'object_type' => 'song', 'user' => 0]);
                $songs[$title] = $song;
            }
        }

        // Rock Song is on Favorites; Rock Two is on Favorites and Workout; Pop Two is on Workout
        $favorites  = self::insert('playlist', ['name' => 'Favorites', 'user' => 2, 'type' => 'public', 'date' => 1, 'last_update' => 1]);
        $workout    = self::insert('playlist', ['name' => 'Workout', 'user' => 2, 'type' => 'public', 'date' => 1, 'last_update' => 1]);
        foreach ([[$favorites, 'Rock Song'], [$favorites, 'Rock Two'], [$workout, 'Rock Two'], [$workout, 'Pop Two']] as $track => [$playlist, $title]) {
            self::insert('playlist_data', ['playlist' => $playlist, 'object_id' => $songs[$title], 'object_type' => 'song', 'track' => $track]);
        }
    }

    /**
     * @return array<string, array{string, string, string}> type, rule, input that matches something
     */
    public static function soundsLikeRules(): array
    {
        $cases = [];
        foreach (['album', 'album_disk'] as $type) {
            foreach (['album_artist' => 'Rocky', 'song_artist' => 'Rocky', 'song' => 'Rock Two', 'song_genre' => 'Rock', 'playlist_name' => 'Favorites', 'file' => '/Rock Two.mp3', 'mbid_song' => 'mbid-rock-two', 'mbid_artist' => 'artist-rocky'] as $rule => $input) {
                $cases[$type . ' ' . $rule] = [$type, $rule, $input];
            }
        }

        foreach (['album' => 'Both Album', 'song' => 'Rock Two', 'song_genre' => 'Rock', 'playlist_name' => 'Favorites', 'file' => '/Rock Two.mp3', 'mbid_song' => 'mbid-rock-two', 'mbid_album' => 'album-both'] as $rule => $input) {
            $cases['artist ' . $rule] = ['artist', $rule, $input];
        }

        return $cases;
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('rules')]
    public function testANegativeOperatorExcludesEverythingThatHasAMatch(string $type, string $rule, string $operator, string $input, array $expected): void
    {
        $labels = array_flip(self::$ids[$type]);
        $got    = array_values(array_unique(array_map(static fn(int $id): string => $labels[$id] ?? '#' . $id, $this->search($type, $rule, $operator, $input))));
        sort($got);
        sort($expected);

        $this->assertSame($expected, $got);
    }

    #[DataProvider('soundsLikeRules')]
    public function testDoesNotSoundLikeIsTheComplementOfSoundsLike(string $type, string $rule, string $input): void
    {
        $sounds    = array_values(array_unique($this->search($type, $rule, 'sounds', $input)));
        $notSounds = array_values(array_unique($this->search($type, $rule, 'notsounds', $input)));

        $this->assertNotSame([], $sounds, 'the input must match something');
        $this->assertSame([], array_values(array_intersect($sounds, $notSounds)));
        $this->assertEqualsCanonicalizing(array_values(self::$ids[$type]), array_merge($sounds, $notSounds));
    }
}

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
 * A negative operator on a rule that joins several rows per song must exclude every song that has a match.
 */
class SongNegativeOperatorDatabaseTest extends SearchDatabaseTestCase
{
    /** @var array<string, int> song ids by label */
    private static array $songs = [];

    /**
     * @return array<string, array{string, string, string, string[]}> rule, operator, input, expected labels
     */
    public static function rules(): array
    {
        $noRock = ['pop', 'nobody', 'quiet'];
        $all    = ['rock', 'both', 'pop', 'nobody', 'quiet'];
        $notQ   = ['rock', 'both', 'pop', 'nobody'];

        return [
            'artist contains' => ['song_artist', 'contain', 'rock', ['rock', 'both']],
            'artist does not contain' => ['song_artist', 'notcontain', 'rock', $noRock],
            'artist is' => ['song_artist', 'equal', 'Rocky', ['rock', 'both']],
            'artist is not' => ['song_artist', 'not equal', 'Rocky', $noRock],
            'artist regexp' => ['song_artist', 'regexp', '^Rocky$', ['rock', 'both']],
            'artist does not match regexp' => ['song_artist', 'notregexp', '^Rocky$', $noRock],
            'artist does not contain the prefixed name' => ['song_artist', 'notcontain', 'The Rocky', $noRock],
            'artist genre is' => ['artist_genre', 'equal', 'Rock', ['rock', 'both']],
            'artist genre is not' => ['artist_genre', 'not equal', 'Rock', $noRock],
            'artist genre does not contain' => ['artist_genre', 'notcontain', 'ock', $noRock],
            'artist genre does not match regexp' => ['artist_genre', 'notregexp', '^Rock$', $noRock],
            'artist mbid contains' => ['mbid_artist', 'contain', 'rocky', ['rock', 'both']],
            'artist mbid does not contain' => ['mbid_artist', 'notcontain', 'rocky', $noRock],
            'artist mbid is not' => ['mbid_artist', 'not equal', 'artist-rocky', $noRock],
            'playlist name contains' => ['playlist_name', 'contain', 'favorites', ['rock', 'both']],
            'playlist name does not contain' => ['playlist_name', 'notcontain', 'favorites', ['pop', 'nobody', 'quiet']],
            'playlist name is not' => ['playlist_name', 'not equal', 'Favorites', ['pop', 'nobody', 'quiet']],
            'album contains the prefixed name' => ['album', 'contain', 'The Quiet', ['quiet']],
            'album does not contain the prefixed name' => ['album', 'notcontain', 'The Quiet', $notQ],
            'album is not the prefixed name' => ['album', 'not equal', 'The Quiet', $notQ],
            'album does not match regexp' => ['album', 'notregexp', '^The Quiet$', $notQ],
            'album artist does not contain the prefixed name' => ['album_artist', 'notcontain', 'The Quiet', $notQ],
            'album artist is not the prefixed name' => ['album_artist', 'not equal', 'The Quiet Artist', $notQ],
            'every song lacks an unknown artist' => ['song_artist', 'notcontain', 'zzzz', $all],
        ];
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $rocky   = self::insert('artist', ['name' => 'Rocky', 'prefix' => 'The', 'mbid' => 'artist-rocky']);
        $popStar = self::insert('artist', ['name' => 'Pop Star', 'mbid' => 'artist-pop']);
        $other   = self::insert('artist', ['name' => 'Someone Else']);

        $rockTag = self::insert('tag', ['name' => 'Rock', 'is_hidden' => 0]);
        $popTag  = self::insert('tag', ['name' => 'Pop', 'is_hidden' => 0]);
        self::insert('tag_map', ['tag_id' => $rockTag, 'object_id' => $rocky, 'object_type' => 'artist', 'user' => 0]);
        self::insert('tag_map', ['tag_id' => $popTag, 'object_id' => $popStar, 'object_type' => 'artist', 'user' => 0]);

        $quiet = self::insert('artist', ['name' => 'Quiet Artist', 'prefix' => 'The']);

        // `both` has Rocky and Pop Star, `nobody` has no artist row at all, `quiet` has a prefixed artist and album
        $layout = [
            'rock' => [$rocky],
            'both' => [$rocky, $popStar],
            'pop' => [$popStar],
            'nobody' => [],
            'quiet' => [$quiet],
        ];
        foreach ($layout as $label => $artists) {
            $album = ($label === 'quiet')
                ? self::insert('album', ['name' => 'Quiet', 'prefix' => 'The', 'album_artist' => $quiet, 'catalog' => $catalog])
                : self::insert('album', ['name' => 'Album ' . $label, 'album_artist' => $other, 'catalog' => $catalog]);
            $song  = self::insert('song', ['file' => '/' . $label . '.mp3', 'catalog' => $catalog, 'album' => $album, 'artist' => $artists[0] ?? 0, 'title' => $label, 'enabled' => 1]);
            foreach ($artists as $artist) {
                self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $song, 'object_type' => 'song']);
            }

            self::$songs[$label] = $song;
        }

        // `rock` and `both` are on Favorites, `both` is also on Workout
        $favorites  = self::insert('playlist', ['name' => 'Favorites', 'user' => 2, 'type' => 'public', 'date' => 1, 'last_update' => 1]);
        $workout    = self::insert('playlist', ['name' => 'Workout', 'user' => 2, 'type' => 'public', 'date' => 1, 'last_update' => 1]);
        foreach ([[$favorites, 'rock'], [$favorites, 'both'], [$workout, 'both']] as $track => [$playlist, $label]) {
            self::insert('playlist_data', ['playlist' => $playlist, 'object_id' => self::$songs[$label], 'object_type' => 'song', 'track' => $track]);
        }
    }

    /**
     * @return array<string, array{string, string}> rule, input that matches something
     */
    public static function soundsLikeRules(): array
    {
        return [
            'song artist' => ['song_artist', 'Rocky'],
            'album' => ['album', 'Quiet'],
            'album artist' => ['album_artist', 'Quiet Artist'],
            'artist genre' => ['artist_genre', 'Rock'],
            'artist mbid' => ['mbid_artist', 'artist-rocky'],
            'playlist name' => ['playlist_name', 'Favorites'],
        ];
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('rules')]
    public function testASongWithAMatchIsNeverReturnedByANegativeOperator(string $rule, string $operator, string $input, array $expected): void
    {
        $got = $this->search('song', $rule, $operator, $input);

        $this->assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$songs[$label], $expected), $got);
    }

    #[DataProvider('soundsLikeRules')]
    public function testDoesNotSoundLikeIsTheComplementOfSoundsLike(string $rule, string $input): void
    {
        $sounds    = array_values(array_unique($this->search('song', $rule, 'sounds', $input)));
        $notSounds = array_values(array_unique($this->search('song', $rule, 'notsounds', $input)));

        $this->assertNotSame([], $sounds, 'the input must match something');
        $this->assertSame([], array_values(array_intersect($sounds, $notSounds)));
        $this->assertEqualsCanonicalizing(array_values(self::$songs), array_merge($sounds, $notSounds));
    }
}

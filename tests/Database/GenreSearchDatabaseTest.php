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
 * A negative genre or mood operator must return exactly the songs a positive one leaves out.
 */
class GenreSearchDatabaseTest extends SearchDatabaseTestCase
{
    /** @var array<string, int> song ids by label */
    private static array $songs = [];

    /**
     * @return array<string, array{string, string, string, string[], string[]}> rule, operator, input, expected labels, excluded labels
     */
    public static function rules(): array
    {
        return [
            'genre is Rock' => ['genre', 'equal', 'Rock', ['rock', 'rockpop'], []],
            'genre is not Rock' => ['genre', 'not equal', 'Rock', ['pop', 'none', 'hidden'], ['rock', 'rockpop']],
            'genre contains ock' => ['genre', 'contain', 'ock', ['rock', 'rockpop'], []],
            'genre does not contain ock' => ['genre', 'notcontain', 'ock', ['pop', 'none', 'hidden'], ['rock', 'rockpop']],
            'genre regexp ^Rock$' => ['genre', 'regexp', '^Rock$', ['rock', 'rockpop'], []],
            'genre not regexp ^Rock$' => ['genre', 'notregexp', '^Rock$', ['pop', 'none', 'hidden'], ['rock', 'rockpop']],
            'genre sounds like Rock' => ['genre', 'sounds', 'Rock', ['rock', 'rockpop'], []],
            'genre does not sound like Rock' => ['genre', 'notsounds', 'Rock', ['pop', 'none', 'hidden'], ['rock', 'rockpop']],
            'mood sounds like Happy' => ['mood', 'sounds', 'Happy', ['rock', 'rockpop'], []],
            'mood does not sound like Happy' => ['mood', 'notsounds', 'Happy', ['pop', 'none', 'hidden'], ['rock', 'rockpop']],
            'mood is Happy' => ['mood', 'equal', 'Happy', ['rock', 'rockpop'], []],
            'mood is not Happy' => ['mood', 'not equal', 'Happy', ['pop', 'none', 'hidden'], ['rock', 'rockpop']],
            'mood does not contain app' => ['mood', 'notcontain', 'app', ['pop', 'none', 'hidden'], ['rock', 'rockpop']],
        ];
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $artist  = self::insert('artist', ['name' => 'Artist']);
        $album   = self::insert('album', ['name' => 'Album', 'album_artist' => $artist, 'catalog' => $catalog]);

        $rock        = self::insert('tag', ['name' => 'Rock', 'is_hidden' => 0]);
        $pop         = self::insert('tag', ['name' => 'Pop', 'is_hidden' => 0]);
        $hiddenGenre = self::insert('tag', ['name' => 'Hidden Rock', 'is_hidden' => 1]);
        $happy       = self::insert('mood', ['name' => 'Happy']);
        $sad         = self::insert('mood', ['name' => 'Sad']);

        $layout = [
            'rock' => [[$rock], [$happy]],
            'rockpop' => [[$rock, $pop], [$happy, $sad]],
            'pop' => [[$pop], [$sad]],
            'none' => [[], []],
            'hidden' => [[$hiddenGenre], []],
        ];
        foreach ($layout as $label => [$tags, $moods]) {
            $song = self::insert('song', ['file' => '/' . $label . '.mp3', 'catalog' => $catalog, 'album' => $album, 'artist' => $artist, 'title' => $label, 'enabled' => 1]);
            foreach ($tags as $tag) {
                self::insert('tag_map', ['tag_id' => $tag, 'object_id' => $song, 'object_type' => 'song', 'user' => 0]);
            }

            foreach ($moods as $mood) {
                self::insert('mood_map', ['mood_id' => $mood, 'object_id' => $song, 'object_type' => 'song']);
            }

            self::$songs[$label] = $song;
        }
    }

    /**
     * @param string[] $expected
     * @param string[] $excluded
     */
    #[DataProvider('rules')]
    public function testSongSearchReturnsExactlyTheExpectedSongs(string $rule, string $operator, string $input, array $expected, array $excluded): void
    {
        $got = $this->search('song', $rule, $operator, $input);

        $this->assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$songs[$label], $expected), $got);
        foreach ($excluded as $label) {
            $this->assertNotContains(self::$songs[$label], $got, $label . ' has a match and must be excluded');
        }
    }
}

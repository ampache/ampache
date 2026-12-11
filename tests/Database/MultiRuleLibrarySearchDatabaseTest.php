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
 * Several rules in one album, album disk or artist search, positive and negative together, must give what each
 * rule gives on its own combined with the logic operator.
 */
class MultiRuleLibrarySearchDatabaseTest extends SearchDatabaseTestCase
{
    /**
     * @var array<string, array{artists: string[], genres: string[], songs: list<array{0: string, 1: string[], 2: string[]}>}> album label => album artists, album genres, songs of [artist, genres, playlists]
     */
    private const array ALBUMS = [
        'a1' => ['artists' => ['Alpha'], 'genres' => ['Rock', 'Pop'], 'songs' => [['Alpha', ['Rock'], ['Mix1']]]],
        'a2' => ['artists' => ['Beta'], 'genres' => ['Rock'], 'songs' => [['Beta', ['Jazz'], []]]],
        'a3' => ['artists' => ['Alpha', 'Gamma'], 'genres' => ['Pop', 'Jazz'], 'songs' => [['Alpha', ['Pop'], ['Mix1']], ['Gamma', ['Rock'], ['Mix2']]]],
        'a4' => ['artists' => ['Beta'], 'genres' => [], 'songs' => []],
        'a6' => ['artists' => ['Delta'], 'genres' => ['Rock'], 'songs' => [['Delta', ['Pop'], ['Mix1']]]],
        'a5' => ['artists' => ['Gamma'], 'genres' => ['Rock', 'Pop', 'Jazz'], 'songs' => [['Gamma', ['Rock', 'Pop'], ['Mix2']]]],
    ];

    /** @var array<string, string[]> */
    private const array ARTIST_GENRES = ['Alpha' => ['Rock', 'Pop'], 'Beta' => ['Rock'], 'Gamma' => ['Pop', 'Jazz'], 'Delta' => ['Rock'], 'Epsilon' => ['Jazz']];

    /** @var array<string, array<string, int>> ids by type and label */
    private static array $ids = [];

    /**
     * @return array<string, array{string, list<array{0: string, 1: string, 2: string, 3?: int}>, string, array<int, string>}> type, rules as role, operator and input, logic, group operators
     */
    public static function combinations(): array
    {
        $combos = [
            'is rock and is pop and is not jazz' => [[['genre', 'equal', 'Rock'], ['genre', 'equal', 'Pop'], ['genre', 'not equal', 'Jazz']], 'and', []],
            'is rock and is not pop' => [[['genre', 'equal', 'Rock'], ['genre', 'not equal', 'Pop']], 'and', []],
            'is not rock and is not pop' => [[['genre', 'not equal', 'Rock'], ['genre', 'not equal', 'Pop']], 'and', []],
            'is not rock or is not pop' => [[['genre', 'not equal', 'Rock'], ['genre', 'not equal', 'Pop']], 'or', []],
            'people Alpha and not Beta' => [[['people', 'contain', 'Alpha'], ['people', 'notcontain', 'Beta']], 'and', []],
            'people not Alpha and not Beta' => [[['people', 'notcontain', 'Alpha'], ['people', 'notcontain', 'Beta']], 'and', []],
            'song genre Rock and not Jazz' => [[['songgenre', 'equal', 'Rock'], ['songgenre', 'not equal', 'Jazz']], 'and', []],
            'song genre not Rock and not Pop' => [[['songgenre', 'not equal', 'Rock'], ['songgenre', 'not equal', 'Pop']], 'and', []],
            'playlist Mix1 and not Mix2' => [[['playlist', 'contain', 'Mix1'], ['playlist', 'notcontain', 'Mix2']], 'and', []],
            'playlist not Mix1 and not Mix2' => [[['playlist', 'notcontain', 'Mix1'], ['playlist', 'notcontain', 'Mix2']], 'and', []],
            'genre rock and people not Beta and playlist not Mix2' => [[['genre', 'equal', 'Rock'], ['people', 'notcontain', 'Beta'], ['playlist', 'notcontain', 'Mix2']], 'and', []],
            'genre not rock or people Gamma or playlist Mix1' => [[['genre', 'not equal', 'Rock'], ['people', 'contain', 'Gamma'], ['playlist', 'contain', 'Mix1']], 'or', []],
            'group (rock and song not jazz) or group (playlist Mix2)' => [[['genre', 'equal', 'Rock', 1], ['songgenre', 'not equal', 'Jazz', 1], ['playlist', 'contain', 'Mix2', 2]], 'or', [1 => 'and', 2 => 'and']],
            'group (not rock or not pop) and group (people not Beta)' => [[['genre', 'not equal', 'Rock', 1], ['genre', 'not equal', 'Pop', 1], ['people', 'notcontain', 'Beta', 2]], 'and', [1 => 'or', 2 => 'and']],
        ];

        $cases = [];
        foreach (['album', 'album_disk', 'artist'] as $type) {
            foreach ($combos as $name => [$rules, $logic, $groups]) {
                $cases[$type . ': ' . $name] = [$type, $rules, $logic, $groups];
            }
        }

        return $cases;
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $tags    = [];
        foreach (['Rock', 'Pop', 'Jazz'] as $genre) {
            $tags[$genre] = self::insert('tag', ['name' => $genre, 'is_hidden' => 0]);
        }

        $artists = [];
        foreach (self::ARTIST_GENRES as $name => $genres) {
            $artists[$name]             = self::insert('artist', ['name' => $name]);
            self::$ids['artist'][$name] = $artists[$name];
            foreach ($genres as $genre) {
                self::insert('tag_map', ['tag_id' => $tags[$genre], 'object_id' => $artists[$name], 'object_type' => 'artist', 'user' => 0]);
            }
        }

        $lists = [];
        foreach (['Mix1', 'Mix2'] as $name) {
            $lists[$name] = self::insert('playlist', ['name' => $name, 'user' => 1, 'type' => 'public', 'date' => 1, 'last_update' => 1]);
        }

        foreach (self::ALBUMS as $label => $data) {
            $album = self::insert('album', ['name' => $label, 'album_artist' => $artists[$data['artists'][0]], 'catalog' => $catalog]);
            $disk  = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => $catalog]);

            self::$ids['album'][$label]      = $album;
            self::$ids['album_disk'][$label] = $disk;
            foreach ($data['genres'] as $genre) {
                self::insert('tag_map', ['tag_id' => $tags[$genre], 'object_id' => $album, 'object_type' => 'album', 'user' => 0]);
                self::insert('tag_map', ['tag_id' => $tags[$genre], 'object_id' => $disk, 'object_type' => 'album_disk', 'user' => 0]);
            }

            foreach ($data['artists'] as $artist) {
                self::insert('album_map', ['album_id' => $album, 'object_id' => $artists[$artist], 'object_type' => 'album']);
                self::insert('artist_map', ['artist_id' => $artists[$artist], 'object_id' => $album, 'object_type' => 'album']);
            }

            foreach ($data['songs'] as $number => [$artist, $genres, $playlists]) {
                $song = self::insert('song', ['file' => '/' . $label . $number . '.mp3', 'catalog' => $catalog, 'album' => $album, 'album_disk' => $disk, 'artist' => $artists[$artist], 'title' => $label . $number, 'enabled' => 1]);
                self::insert('album_map', ['album_id' => $album, 'object_id' => $artists[$artist], 'object_type' => 'song']);
                self::insert('artist_map', ['artist_id' => $artists[$artist], 'object_id' => $song, 'object_type' => 'song']);
                foreach ($genres as $genre) {
                    self::insert('tag_map', ['tag_id' => $tags[$genre], 'object_id' => $song, 'object_type' => 'song', 'user' => 0]);
                }

                foreach ($playlists as $position => $list) {
                    self::insert('playlist_data', ['playlist' => $lists[$list], 'object_id' => $song, 'object_type' => 'song', 'track' => $position + 1]);
                }
            }
        }
    }

    /**
     * @return array{genre: string[], people: string[], songgenre: string[], playlist: string[]}
     */
    private static function albumSets(string $label): array
    {
        $data = self::ALBUMS[$label];
        $sets = ['genre' => $data['genres'], 'people' => [], 'songgenre' => [], 'playlist' => []];
        foreach ($data['songs'] as [$artist, $genres, $playlists]) {
            $sets['people'][]    = $artist;
            $sets['songgenre']   = [...$sets['songgenre'], ...$genres];
            $sets['playlist']    = [...$sets['playlist'], ...$playlists];
        }

        return $sets;
    }

    /**
     * @return array{genre: string[], people: string[], songgenre: string[], playlist: string[]}
     */
    private static function artistSets(string $artist): array
    {
        $sets = ['genre' => self::ARTIST_GENRES[$artist], 'people' => [], 'songgenre' => [], 'playlist' => []];
        foreach (self::ALBUMS as $label => $data) {
            if (in_array($artist, $data['artists'], true) || array_any($data['songs'], static fn(array $song): bool => $song[0] === $artist)) {
                $sets['people'][] = $label;
            }

            foreach ($data['songs'] as [$songArtist, $genres, $playlists]) {
                if ($songArtist === $artist) {
                    $sets['songgenre'] = [...$sets['songgenre'], ...$genres];
                    $sets['playlist']  = [...$sets['playlist'], ...$playlists];
                }

                // an artist is also on the playlists of the songs on an album it is an album artist of
                if (in_array($artist, $data['artists'], true)) {
                    $sets['playlist'] = [...$sets['playlist'], ...$playlists];
                }
            }
        }

        return $sets;
    }

    /**
     * @param string[] $values
     */
    private static function ruleHolds(array $values, bool $exact, string $operator, string $input): bool
    {
        $has = $exact
            ? in_array($input, $values, true)
            : array_any($values, static fn(string $value): bool => str_contains($value, $input));

        return in_array($operator, ['not equal', 'notcontain'], true) ? !$has : $has;
    }

    /**
     * @param list<array{0: string, 1: string, 2: string, 3?: int}> $rules
     * @param array<int, string> $groupOperators
     */
    #[DataProvider('combinations')]
    public function testManyRulesGiveTheCombinationOfEachRule(string $type, array $rules, string $logic, array $groupOperators): void
    {
        $names = ($type === 'artist')
            ? ['genre' => 'genre', 'people' => 'album', 'songgenre' => 'song_genre', 'playlist' => 'playlist_name']
            : ['genre' => 'genre', 'people' => 'song_artist', 'songgenre' => 'song_genre', 'playlist' => 'playlist_name'];

        $search   = [];
        $expected = [];
        foreach ($rules as $rule) {
            // an artist is found by the albums it appears on, named by label
            $input    = ($type === 'artist' && $rule[0] === 'people') ? ['Alpha' => 'a1', 'Beta' => 'a2', 'Gamma' => 'a3'][$rule[2]] : $rule[2];
            $search[] = isset($rule[3]) ? [$names[$rule[0]], $rule[1], $input, $rule[3]] : [$names[$rule[0]], $rule[1], $input];
        }

        foreach (array_keys(self::$ids[$type === 'album_disk' ? 'album' : $type]) as $label) {
            $sets    = ($type === 'artist') ? self::artistSets($label) : self::albumSets($label);
            $results = [];
            $groups  = [];
            foreach ($rules as $number => $rule) {
                $holds = self::ruleHolds($sets[$rule[0]], $rule[0] === 'genre' || $rule[0] === 'songgenre', $rule[1], $search[$number][2]);
                if (isset($rule[3])) {
                    $groups[$rule[3]][] = $holds;
                } else {
                    $results[] = $holds;
                }
            }

            foreach ($groups as $group => $matches) {
                $results[] = (($groupOperators[$group] ?? 'and') === 'or') ? in_array(true, $matches, true) : !in_array(false, $matches, true);
            }

            if (($logic === 'or') ? in_array(true, $results, true) : !in_array(false, $results, true)) {
                $expected[] = self::$ids[$type][$label];
            }
        }

        $got = array_values(array_unique($this->searchRules($type, $search, $logic, $groupOperators)));

        $this->assertNotSame([], $expected, 'the combination must match something');
        $this->assertEqualsCanonicalizing($expected, $got);
    }
}

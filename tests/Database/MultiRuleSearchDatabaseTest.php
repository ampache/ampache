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
 * Several rules in one search, positive and negative together, must give what each rule gives on its own
 * combined with the logic operator: the items with the yes rules and without the no rules.
 */
class MultiRuleSearchDatabaseTest extends SearchDatabaseTestCase
{
    /**
     * @var array<string, array{genres: string[], artists: string[], playlists: string[]}>
     */
    private const array SONGS = [
        'one' => ['genres' => ['Rock', 'Pop'], 'artists' => ['Alpha'], 'playlists' => ['Mix1']],
        'two' => ['genres' => ['Rock'], 'artists' => ['Beta'], 'playlists' => []],
        'three' => ['genres' => ['Pop', 'Jazz'], 'artists' => ['Alpha'], 'playlists' => ['Mix1', 'Mix2']],
        'four' => ['genres' => [], 'artists' => ['Beta'], 'playlists' => []],
        'five' => ['genres' => ['Rock', 'Pop', 'Jazz'], 'artists' => ['Gamma'], 'playlists' => ['Mix2']],
        'six' => ['genres' => ['Rock'], 'artists' => ['Alpha', 'Beta'], 'playlists' => ['Mix1']],
    ];

    /** @var array<string, int> song ids by label */
    private static array $songs = [];

    /**
     * @return array<string, array{list<array{0: string, 1: string, 2: string, 3?: int}>, string, array<int, string>}> rules, logic, group operators
     */
    public static function combinations(): array
    {
        return [
            'is rock and is pop and is not jazz' => [[['genre', 'equal', 'Rock'], ['genre', 'equal', 'Pop'], ['genre', 'not equal', 'Jazz']], 'and', []],
            'is rock and is not pop' => [[['genre', 'equal', 'Rock'], ['genre', 'not equal', 'Pop']], 'and', []],
            'is not rock and is not pop' => [[['genre', 'not equal', 'Rock'], ['genre', 'not equal', 'Pop']], 'and', []],
            'is not rock or is not pop' => [[['genre', 'not equal', 'Rock'], ['genre', 'not equal', 'Pop']], 'or', []],
            'is jazz or is not rock' => [[['genre', 'equal', 'Jazz'], ['genre', 'not equal', 'Rock']], 'or', []],
            'artist is Alpha and artist is not Beta' => [[['song_artist', 'contain', 'Alpha'], ['song_artist', 'notcontain', 'Beta']], 'and', []],
            'artist is not Alpha and artist is not Beta' => [[['song_artist', 'notcontain', 'Alpha'], ['song_artist', 'notcontain', 'Beta']], 'and', []],
            'artist is not Alpha or playlist is not Mix1' => [[['song_artist', 'notcontain', 'Alpha'], ['playlist_name', 'notcontain', 'Mix1']], 'or', []],
            'playlist is Mix1 and playlist is not Mix2' => [[['playlist_name', 'contain', 'Mix1'], ['playlist_name', 'notcontain', 'Mix2']], 'and', []],
            'playlist is not Mix1 and playlist is not Mix2' => [[['playlist_name', 'notcontain', 'Mix1'], ['playlist_name', 'notcontain', 'Mix2']], 'and', []],
            'genre rock and artist not Beta and playlist not Mix2' => [[['genre', 'equal', 'Rock'], ['song_artist', 'notcontain', 'Beta'], ['playlist_name', 'notcontain', 'Mix2']], 'and', []],
            'genre not rock or artist Gamma or playlist Mix1' => [[['genre', 'not equal', 'Rock'], ['song_artist', 'contain', 'Gamma'], ['playlist_name', 'contain', 'Mix1']], 'or', []],
            'group (rock and not jazz) or group (playlist Mix2)' => [[['genre', 'equal', 'Rock', 1], ['genre', 'not equal', 'Jazz', 1], ['playlist_name', 'contain', 'Mix2', 2]], 'or', [1 => 'and', 2 => 'and']],
            'group (not rock or not pop) and group (artist not Beta)' => [[['genre', 'not equal', 'Rock', 1], ['genre', 'not equal', 'Pop', 1], ['song_artist', 'notcontain', 'Beta', 2]], 'and', [1 => 'or', 2 => 'and']],
            'group (is pop or is jazz) and not rock' => [[['genre', 'equal', 'Pop', 1], ['genre', 'equal', 'Jazz', 1], ['genre', 'not equal', 'Rock', 2]], 'and', [1 => 'or', 2 => 'and']],
        ];
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $tags    = [];
        $artists = [];
        $lists   = [];
        foreach (self::SONGS as $label => $data) {
            foreach ($data['genres'] as $genre) {
                $tags[$genre] ??= self::insert('tag', ['name' => $genre, 'is_hidden' => 0]);
            }

            foreach ($data['artists'] as $artist) {
                $artists[$artist] ??= self::insert('artist', ['name' => $artist]);
            }

            foreach ($data['playlists'] as $list) {
                $lists[$list] ??= self::insert('playlist', ['name' => $list, 'user' => 1, 'type' => 'public', 'date' => 1, 'last_update' => 1]);
            }
        }

        $album = self::insert('album', ['name' => 'Album', 'album_artist' => $artists['Alpha'], 'catalog' => $catalog]);
        foreach (self::SONGS as $label => $data) {
            $song = self::insert('song', ['file' => '/' . $label . '.mp3', 'catalog' => $catalog, 'album' => $album, 'artist' => $artists[$data['artists'][0]], 'title' => $label, 'enabled' => 1]);
            foreach ($data['genres'] as $genre) {
                self::insert('tag_map', ['tag_id' => $tags[$genre], 'object_id' => $song, 'object_type' => 'song', 'user' => 0]);
            }

            foreach ($data['artists'] as $artist) {
                self::insert('artist_map', ['artist_id' => $artists[$artist], 'object_id' => $song, 'object_type' => 'song']);
            }

            foreach ($data['playlists'] as $position => $list) {
                self::insert('playlist_data', ['playlist' => $lists[$list], 'object_id' => $song, 'object_type' => 'song', 'track' => $position + 1]);
            }

            self::$songs[$label] = $song;
        }
    }

    /**
     * @param array{genres: string[], artists: string[], playlists: string[]} $data
     */
    private static function ruleHolds(array $data, string $rule, string $operator, string $input): bool
    {
        $values = match ($rule) {
            'genre' => $data['genres'],
            'song_artist' => $data['artists'],
            default => $data['playlists'],
        };
        $has = ($rule === 'genre')
            ? in_array($input, $values, true)
            : array_any($values, static fn(string $value): bool => str_contains($value, $input));

        return in_array($operator, ['not equal', 'notcontain'], true) ? !$has : $has;
    }

    /**
     * @param list<array{0: string, 1: string, 2: string, 3?: int}> $rules
     * @param array<int, string> $groupOperators
     */
    #[DataProvider('combinations')]
    public function testManyRulesGiveTheCombinationOfEachRule(array $rules, string $logic, array $groupOperators): void
    {
        $expected = [];
        foreach (self::SONGS as $label => $data) {
            $results = [];
            $groups  = [];
            foreach ($rules as $rule) {
                $holds = self::ruleHolds($data, $rule[0], $rule[1], $rule[2]);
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
                $expected[] = self::$songs[$label];
            }
        }

        $got = array_values(array_unique($this->searchRules('song', $rules, $logic, $groupOperators)));

        $this->assertNotSame([], $expected, 'the combination must match something');
        $this->assertEqualsCanonicalizing($expected, $got);
    }
}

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
 * The label, genre, playlist and user rules, each over three rows with different values.
 */
class NamedItemRuleDatabaseTest extends SearchDatabaseTestCase
{
    /** @var array<string, array<string, int>> row ids by type then label */
    private static array $ids = [];

    /**
     * @return array<string, array{string, string, string, string, string[]}> type, rule, operator, input, expected labels
     */
    public static function rules(): array
    {
        return [
            'label title contains' => ['label', 'title', 'contain', 'eta', ['b']],
            'label title is not' => ['label', 'title', 'not equal', 'Alpha', ['b', 'c']],
            'label category is' => ['label', 'category', 'equal', 'indie', ['a']],
            'label category does not contain' => ['label', 'category', 'notcontain', 'indie', ['b', 'c']],
            'label id is' => ['label', 'id', 'equal', '@b', ['b']],
            'genre title contains' => ['tag', 'title', 'contain', 'ock', ['b']],
            'genre title is not' => ['tag', 'title', 'not equal', 'Jazz', ['b', 'c']],
            'genre artist count at least' => ['tag', 'artist_count', 'gte', '2', ['b', 'c']],
            'genre album count is' => ['tag', 'album_count', 'equal', '1', ['a']],
            'genre song count after' => ['tag', 'song_count', 'gt', '5', ['b', 'c']],
            'playlist title contains' => ['playlist', 'title', 'contain', 'eta', ['b']],
            'playlist title is not' => ['playlist', 'title', 'not equal', 'Alpha', ['b', 'c']],
            'playlist type private' => ['playlist', 'type', 'equal', '1', ['a']],
            'playlist type public' => ['playlist', 'type', 'equal', '0', ['b', 'c']],
            'playlist owner is' => ['playlist', 'owner', 'equal', '2', ['a', 'b', 'c']],
            'playlist id is' => ['playlist', 'id', 'equal', '@c', ['c']],
            'user name contains' => ['user', 'name', 'contain', 'bet', ['b']],
            'user name reads the email' => ['user', 'name', 'contain', 'gamma@', ['c']],
            'user name is not' => ['user', 'name', 'not equal', 'alpha', ['b', 'c']],
            'username starts with' => ['user', 'username', 'start', 'al', ['a']],
            'username is not' => ['user', 'username', 'not equal', 'alpha', ['b', 'c']],
            'full name contains' => ['user', 'fullname', 'contain', 'Bee', ['b']],
            'full name does not contain keeps an empty name' => ['user', 'fullname', 'notcontain', 'Bee', ['a', 'c']],
            'email ends with' => ['user', 'email', 'end', '.org', ['a']],
            'email does not end with keeps an empty email' => ['user', 'email', 'notcontain', 'alpha', ['b', 'c']],
        ];
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        foreach (['a' => ['Alpha', 'indie'], 'b' => ['Beta', 'major'], 'c' => ['Gamma', 'major']] as $label => [$name, $category]) {
            self::$ids['label'][$label] = self::insert('label', ['name' => $name, 'category' => $category]);
        }

        $genres = ['a' => ['Jazz', 1, 1, 5], 'b' => ['Rock', 2, 2, 10], 'c' => ['Metal', 3, 3, 15]];
        foreach ($genres as $label => [$name, $artists, $albums, $songs]) {
            self::$ids['tag'][$label] = self::insert('tag', ['name' => $name, 'artist' => $artists, 'album' => $albums, 'song' => $songs, 'is_hidden' => 0]);
        }

        $playlists = ['a' => ['Alpha', 'private'], 'b' => ['Beta', 'public'], 'c' => ['Gamma', 'public']];
        foreach ($playlists as $label => [$name, $type]) {
            self::$ids['playlist'][$label] = self::insert('playlist', ['name' => $name, 'user' => 2, 'type' => $type, 'username' => 'owner', 'date' => time(), 'last_update' => time()]);
        }

        $users = [
            'a' => ['alpha', 'Alice A', 'alpha@example.org'],
            'b' => ['bravo', 'Bee Bee', 'beta@example.com'],
            'c' => ['charlie', '', 'gamma@example.com'],
        ];
        foreach ($users as $label => [$username, $fullname, $email]) {
            self::$ids['user'][$label] = self::insert('user', ['username' => $username, 'fullname' => $fullname, 'email' => $email, 'password' => 'x', 'access' => 25, 'disabled' => 0, 'create_date' => time()]);
        }
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('rules')]
    public function testRuleReturnsExactlyTheExpectedRows(string $type, string $rule, string $operator, string $input, array $expected): void
    {
        if (str_starts_with($input, '@')) {
            $input = (string) self::$ids[$type][substr($input, 1)];
        }

        $got = array_values(array_unique($this->search($type, $rule, $operator, $input)));

        self::assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$ids[$type][$label], $expected), $got);
    }
}

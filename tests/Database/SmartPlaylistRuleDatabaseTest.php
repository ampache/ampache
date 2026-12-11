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
 * The `smartplaylist` rule matches the songs of a saved search, an item through any of its songs, and "is not"
 * leaves out every item with a song in it; a private search of another user is ignored.
 */
class SmartPlaylistRuleDatabaseTest extends SearchDatabaseTestCase
{
    /**
     * @var array<string, list<string>> the song titles of each album
     */
    private const array ALBUMS = [
        'mixed' => ['alpha one', 'beta one'],
        'matching' => ['alpha two'],
        'other' => ['beta two'],
    ];

    /** @var array<string, array<string, int>> ids by type and label */
    private static array $ids = [];

    private static int $private;
    private static int $public;

    /**
     * @return array<string, array{string, string, list<string>}> type, operator, expected labels
     */
    public static function cases(): array
    {
        return [
            'song is' => ['song', 'equal', ['alpha one', 'alpha two']],
            'song is not' => ['song', 'ne', ['beta one', 'beta two']],
            'album is' => ['album', 'equal', ['mixed', 'matching']],
            'album is not' => ['album', 'ne', ['other']],
            'album_disk is' => ['album_disk', 'equal', ['mixed', 'matching']],
            'album_disk is not' => ['album_disk', 'ne', ['other']],
        ];
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        foreach (self::ALBUMS as $label => $titles) {
            $artist = self::insert('artist', ['name' => $label]);
            $album  = self::insert('album', ['name' => $label, 'album_artist' => $artist, 'catalog' => $catalog]);
            $disk   = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => $catalog]);
            self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $album, 'object_type' => 'album']);
            self::insert('album_map', ['album_id' => $album, 'object_id' => $artist, 'object_type' => 'album']);
            self::insert('album_map', ['album_id' => $album, 'object_id' => $artist, 'object_type' => 'song']);
            self::$ids['album'][$label]      = $album;
            self::$ids['album_disk'][$label] = $disk;
            self::$ids['artist'][$label]     = $artist;
            foreach ($titles as $title) {
                $song = self::insert('song', ['file' => '/' . $title . '.mp3', 'catalog' => $catalog, 'album' => $album, 'album_disk' => $disk, 'artist' => $artist, 'title' => $title, 'enabled' => 1]);
                self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $song, 'object_type' => 'song']);
                self::$ids['song'][$title] = $song;
            }
        }

        $rules         = json_encode([['title', 'contain', 'alpha', null]], JSON_THROW_ON_ERROR);
        self::$public  = self::insert('search', ['user' => 1, 'type' => 'public', 'rules' => $rules, 'name' => 'alpha songs', 'logic_operator' => 'and']);
        self::$private = self::insert('search', ['user' => 1, 'type' => 'private', 'rules' => $rules, 'name' => 'hidden alpha songs', 'logic_operator' => 'and']);
    }

    public function testAnotherUsersPrivateSearchAddsNoCondition(): void
    {
        $all = $this->searchRules('song', []);

        self::assertSame($all, $this->search('song', 'smartplaylist', 'equal', (string) self::$private));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('cases')]
    public function testTheRuleFollowsTheSongsOfTheSavedSearch(string $type, string $operator, array $expected): void
    {
        $got = $this->search($type, 'smartplaylist', $operator, (string) self::$public);

        self::assertSame(count($got), count(array_unique($got)), 'an item is listed once');
        $this->assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$ids[$type][$label], $expected), $got);
    }
}

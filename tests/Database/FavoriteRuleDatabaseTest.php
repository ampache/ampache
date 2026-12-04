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
 * The favorite rules list only items the user flagged, and a "not" operator never brings back an unflagged item or the prefixed name.
 */
class FavoriteRuleDatabaseTest extends SearchDatabaseTestCase
{
    /** @var array<string, array<string, int>> ids by kind then label; a and b are flagged by user 2, c is not */
    private static array $ids = [];

    /**
     * @return array<string, array{string, string, string, string, string[]}> search type, rule, operator, input, expected labels
     */
    public static function rules(): array
    {
        $cases = [];
        foreach ([['album', 'favorite', 'album'], ['album_disk', 'favorite', 'album'], ['artist', 'favorite', 'artist'], ['song', 'favorite_album', 'album'], ['song', 'favorite_artist', 'artist']] as [$type, $rule, $kind]) {
            $name                                       = $type . ' ' . $rule;
            $cases[$name . ' contains']                 = [$type, $rule, 'contain', 'eta', ['b']];
            $cases[$name . ' reads the prefix']         = [$type, $rule, 'equal', 'The Alpha', ['a']];
            $cases[$name . ' is not']                   = [$type, $rule, 'not equal', 'Alpha', ['b']];
            $cases[$name . ' does not contain']         = [$type, $rule, 'notcontain', 'eta', ['a']];
            $cases[$name . ' does not match a pattern'] = [$type, $rule, 'notregexp', '^Beta$', ['a']];
            $cases[$name . ' does not sound like']      = [$type, $rule, 'notsounds', 'Beta', ['a']];
        }

        foreach (['podcast', 'podcast_episode'] as $type) {
            $cases[$type . ' favorite contains']            = [$type, 'favorite', 'contain', 'eta', ['b']];
            $cases[$type . ' favorite is not']              = [$type, 'favorite', 'not equal', 'Alpha', ['b']];
            $cases[$type . ' favorite does not sound like'] = [$type, 'favorite', 'notsounds', 'Beta', ['a']];
        }

        $cases['song favorite contains']            = ['song', 'favorite', 'contain', 'eta', ['b']];
        $cases['song favorite is not']              = ['song', 'favorite', 'not equal', 'Alpha', ['b']];
        $cases['song favorite does not sound like'] = ['song', 'favorite', 'notsounds', 'Beta', ['a']];

        return $cases;
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        foreach (['a' => ['Alpha', 'The', true], 'b' => ['Beta', null, true], 'c' => ['Gamma', null, false]] as $label => [$name, $prefix, $flagged]) {
            $artist = self::insert('artist', ['name' => $name, 'prefix' => $prefix]);
            $album  = self::insert('album', ['name' => $name, 'prefix' => $prefix, 'album_artist' => $artist, 'catalog' => $catalog, 'enabled' => 1]);
            $song   = self::insert('song', ['file' => '/' . $label . '.mp3', 'catalog' => $catalog, 'album' => $album, 'artist' => $artist, 'title' => $name, 'enabled' => 1]);
            self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $song, 'object_type' => 'song']);
            $disk                                 = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => $catalog]);
            self::$ids['artist'][$label]          = $artist;
            self::$ids['album'][$label]           = $album;
            self::$ids['song'][$label]            = $song;
            self::$ids['album_disk'][$label]      = $disk;
            $podcast                              = self::insert('podcast', ['title' => $name, 'feed' => 'https://example.org/' . $label, 'catalog' => $catalog]);
            $episode                              = self::insert('podcast_episode', ['title' => $name, 'podcast' => $podcast, 'catalog' => $catalog, 'enabled' => 1]);
            self::$ids['podcast'][$label]         = $podcast;
            self::$ids['podcast_episode'][$label] = $episode;
            if ($flagged) {
                foreach (['artist' => $artist, 'album' => $album, 'song' => $song, 'podcast' => $podcast, 'podcast_episode' => $episode] as $type => $id) {
                    self::insert('user_flag', ['user' => 2, 'object_id' => $id, 'object_type' => $type, 'date' => time()]);
                }
            }
        }
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('rules')]
    public function testRuleListsOnlyFlaggedItems(string $type, string $rule, string $operator, string $input, array $expected): void
    {
        $got = array_values(array_unique($this->search($type, $rule, $operator, $input)));

        self::assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$ids[$type][$label], $expected), $got);
    }
}

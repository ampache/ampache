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

use Ampache\Config\AmpConfig;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * `catalog_disable` and `catalog_filter` must only remove the items of a hidden catalog from a search, whatever
 * rules it holds: the result is the same search without them, limited to the items in a visible catalog.
 */
class CatalogSearchDatabaseTest extends SearchDatabaseTestCase
{
    private const int USER = 2;

    /** @var array<string, int> catalog ids by name; `off` is disabled and `hidden` is outside the user's filter group */
    private static array $catalogs = [];

    /** @var array<string, array<string, int>> ids by type and label */
    private static array $ids = [];

    /** @var array<string, array<string, string[]>> catalogs by type and label */
    private static array $placement = [];

    /**
     * @return array<string, array{string, string, list<array{0: string, 1: string, 2: string}>, string}> type, mode, rules, logic
     */
    public static function searches(): array
    {
        $rules = [
            'song' => [
                [['genre', 'equal', 'Rock', ], 'and'],
                [['genre', 'not equal', 'Rock'], 'and'],
                [['song_artist', 'notcontain', 'Alpha'], 'and'],
                [['playlist_name', 'notcontain', 'Mix'], 'and'],
                [['anywhere', 'notcontain', 'zzz'], 'and'],
                [['anywhere', 'contain', 'song'], 'and'],
                [['myplayed_times', 'lt', '1'], 'and'],
                [['comment', 'contain', 'note'], 'and'],
            ],
            'album' => [
                [['genre', 'not equal', 'Rock'], 'and'],
                [['song_artist', 'notcontain', 'Alpha'], 'and'],
                [['playlist_name', 'notcontain', 'Mix'], 'and'],
                [['song_genre', 'not equal', 'Rock'], 'and'],
            ],
            'album_disk' => [
                [['genre', 'not equal', 'Rock'], 'and'],
                [['song_artist', 'notcontain', 'Alpha'], 'and'],
                [['playlist_name', 'notcontain', 'Mix'], 'and'],
            ],
            'artist' => [
                [['genre', 'not equal', 'Rock'], 'and'],
                [['album', 'notcontain', 'zzz'], 'and'],
                [['playlist_name', 'notcontain', 'Mix'], 'and'],
                [['song_genre', 'not equal', 'Rock'], 'and'],
            ],
        ];

        $cases = [];
        foreach ($rules as $type => $list) {
            foreach (['disable', 'filter', 'both'] as $mode) {
                foreach ($list as [$rule]) {
                    $cases[sprintf('%s %s: %s %s %s', $type, $mode, $rule[0], $rule[1], $rule[2])] = [$type, $mode, [$rule], 'and'];
                }

                $cases[$type . ' ' . $mode . ': two rules or'] = [$type, $mode, [$list[0][0], $list[1][0]], 'or'];
            }
        }

        return $cases;
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$catalogs = [
            'open' => self::insert('catalog', ['name' => 'open', 'catalog_type' => 'local', 'enabled' => 1]),
            'off' => self::insert('catalog', ['name' => 'off', 'catalog_type' => 'local', 'enabled' => 0]),
            'hidden' => self::insert('catalog', ['name' => 'hidden', 'catalog_type' => 'local', 'enabled' => 1]),
        ];
        $group = self::insert('catalog_filter_group', ['name' => 'limited']);
        foreach (['open', 'off'] as $name) {
            self::insert('catalog_filter_group_map', ['group_id' => $group, 'catalog_id' => self::$catalogs[$name], 'enabled' => 1]);
        }

        self::insert('catalog_filter_group_map', ['group_id' => $group, 'catalog_id' => self::$catalogs['hidden'], 'enabled' => 0]);
        self::insert('user', ['id' => self::USER, 'username' => 'tester', 'access' => 25, 'catalog_filter_group' => $group]);

        $rock = self::insert('tag', ['name' => 'Rock', 'is_hidden' => 0]);
        $mix  = self::insert('playlist', ['name' => 'Mix', 'user' => 1, 'type' => 'public', 'date' => 1, 'last_update' => 1]);

        // label => catalog names its albums and songs live in; an artist is in every catalog of its songs
        $layout = [
            'open_rock' => ['open', true, true],
            'open_plain' => ['open', false, false],
            'off_rock' => ['off', true, false],
            'off_plain' => ['off', false, true],
            'hidden_rock' => ['hidden', true, true],
            'hidden_plain' => ['hidden', false, false],
        ];
        $alpha = self::insert('artist', ['name' => 'Alpha']);
        foreach ($layout as $label => [$catalogName, $isRock, $onList]) {
            $catalog = self::$catalogs[$catalogName];
            $artist  = self::insert('artist', ['name' => $label]);
            $album   = self::insert('album', ['name' => $label, 'album_artist' => $artist, 'catalog' => $catalog]);
            $disk    = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => $catalog]);
            $song    = self::insert('song', ['file' => '/' . $label . '.mp3', 'catalog' => $catalog, 'album' => $album, 'album_disk' => $disk, 'artist' => $artist, 'title' => 'song ' . $label, 'enabled' => 1]);
            self::insert('catalog_map', ['catalog_id' => $catalog, 'object_id' => $artist, 'object_type' => 'artist']);
            self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $song, 'object_type' => 'song']);
            self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $album, 'object_type' => 'album']);
            self::insert('album_map', ['album_id' => $album, 'object_id' => $artist, 'object_type' => 'song']);
            self::insert('album_map', ['album_id' => $album, 'object_id' => $artist, 'object_type' => 'album']);
            self::insert('song_data', ['song_id' => $song, 'comment' => ($isRock ? 'note' : '')]);
            if ($isRock) {
                foreach ([['song', $song], ['album', $album], ['album_disk', $disk], ['artist', $artist]] as [$type, $id]) {
                    self::insert('tag_map', ['tag_id' => $rock, 'object_id' => $id, 'object_type' => $type, 'user' => 0]);
                }
            }

            if ($onList) {
                self::insert('playlist_data', ['playlist' => $mix, 'object_id' => $song, 'object_type' => 'song', 'track' => 1]);
            }

            self::$ids['song'][$label]       = $song;
            self::$ids['album'][$label]      = $album;
            self::$ids['album_disk'][$label] = $disk;
            self::$ids['artist'][$label]     = $artist;
            foreach (['song', 'album', 'album_disk', 'artist'] as $type) {
                self::$placement[$type][$label] = [$catalogName];
            }
        }

        // one artist works in two catalogs, so it is visible through either
        self::insert('catalog_map', ['catalog_id' => self::$catalogs['open'], 'object_id' => self::$ids['artist']['hidden_rock'], 'object_type' => 'artist']);
        self::$placement['artist']['hidden_rock'] = ['hidden', 'open'];
        self::$placement['song']['alpha']         = ['open'];
        self::$ids['song']['alpha']               = self::insert('song', ['file' => '/alpha.mp3', 'catalog' => self::$catalogs['open'], 'album' => self::$ids['album']['open_plain'], 'artist' => $alpha, 'title' => 'song alpha', 'enabled' => 1]);
    }

    /**
     * @param list<array{0: string, 1: string, 2: string}> $rules
     */
    #[DataProvider('searches')]
    public function testCatalogRulesOnlyRemoveHiddenItems(string $type, string $mode, array $rules, string $logic): void
    {
        $visible = match ($mode) {
            'disable' => ['open', 'hidden'],
            'filter' => ['open', 'off'],
            default => ['open'],
        };

        AmpConfig::set('catalog_disable', false, true);
        AmpConfig::set('catalog_filter', false, true);
        $everything = array_values(array_unique($this->searchRules($type, $rules, $logic)));

        AmpConfig::set('catalog_disable', $mode !== 'filter', true);
        AmpConfig::set('catalog_filter', $mode !== 'disable', true);
        $got = array_values(array_unique($this->searchRules($type, $rules, $logic)));

        $labels   = array_flip(self::$ids[$type]);
        $expected = array_values(array_filter(
            $everything,
            static fn(int $id): bool => isset($labels[$id]) && array_intersect(self::$placement[$type][$labels[$id]], $visible) !== []
        ));

        $this->assertEqualsCanonicalizing($expected, $got);
    }
}

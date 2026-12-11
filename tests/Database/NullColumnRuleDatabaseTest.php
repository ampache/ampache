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
 * A negative text operator also lists an item whose column is NULL, as an item with no value does not match the text.
 */
class NullColumnRuleDatabaseTest extends SearchDatabaseTestCase
{
    /** @var array<string, array<string, int>> ids by search type then label; n has no value in any column, v has them all */
    private static array $ids = [];

    /**
     * @return array<string, array{string, string, string, string, string[]}> search type, rule, operator, input, expected labels
     */
    public static function rules(): array
    {
        $columns = [
            'album' => ['version', 'barcode', 'catalog_number', 'release_type', 'release_status', 'mbid'],
            'album_disk' => ['version', 'barcode', 'catalog_number', 'release_type', 'release_status', 'mbid'],
            'artist' => ['summary', 'placeformed', 'mbid'],
            'song' => ['composer', 'comment', 'label', 'lyrics', 'mbid'],
        ];
        $cases = [];
        foreach ($columns as $type => $rules) {
            foreach ($rules as $rule) {
                $name                                       = $type . ' ' . $rule;
                $cases[$name . ' is not']                   = [$type, $rule, 'not equal', 'Other', ['n', 'v']];
                $cases[$name . ' is not the value']         = [$type, $rule, 'not equal', 'Value', ['n']];
                $cases[$name . ' does not contain']         = [$type, $rule, 'notcontain', 'Val', ['n']];
                $cases[$name . ' does not match a pattern'] = [$type, $rule, 'notregexp', '^Value$', ['n']];
                $cases[$name . ' does not sound like']      = [$type, $rule, 'notsounds', 'Value', ['n']];
                $cases[$name . ' contains']                 = [$type, $rule, 'contain', 'Val', ['v']];
            }
        }

        return $cases;
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        foreach (['n' => false, 'v' => true] as $label => $filled) {
            $text   = $filled ? 'Value' : null;
            $artist = self::insert('artist', ['name' => 'Artist ' . $label, 'summary' => $text, 'placeformed' => $text, 'mbid' => $text]);
            $album  = self::insert('album', [
                'name' => 'Album ' . $label, 'album_artist' => $artist, 'catalog' => $catalog, 'enabled' => 1,
                'version' => $text, 'barcode' => $text, 'catalog_number' => $text, 'release_type' => $text, 'release_status' => $text, 'mbid' => $text,
            ]);
            $song   = self::insert('song', ['file' => '/' . $label . '.mp3', 'catalog' => $catalog, 'album' => $album, 'artist' => $artist, 'title' => $label, 'enabled' => 1, 'composer' => $text, 'mbid' => $text]);
            self::insert('song_data', ['song_id' => $song, 'comment' => $text, 'label' => $text, 'lyrics' => $text]);
            self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $song, 'object_type' => 'song']);
            self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $album, 'object_type' => 'album']);
            self::$ids['artist'][$label]     = $artist;
            self::$ids['album'][$label]      = $album;
            self::$ids['song'][$label]       = $song;
            self::$ids['album_disk'][$label] = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => $catalog]);
        }
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('rules')]
    public function testRuleTreatsNullAsNoMatch(string $type, string $rule, string $operator, string $input, array $expected): void
    {
        $got = array_values(array_unique($this->search($type, $rule, $operator, $input)));

        self::assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$ids[$type][$label], $expected), $got);
    }
}

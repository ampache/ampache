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
 * "Another User" rules read what that user rated or loved, not what the searching user did.
 */
class OtherUserSearchDatabaseTest extends SearchDatabaseTestCase
{
    /**
     * @var array<string, array{other: ?int, me: ?int, loved: bool}> the other user's stars, mine, and whether the other user loved it
     */
    private const array ITEMS = [
        'five' => ['other' => 5, 'me' => null, 'loved' => false],
        'four' => ['other' => 4, 'me' => 5, 'loved' => true],
        'two' => ['other' => 2, 'me' => null, 'loved' => false],
        'mine' => ['other' => null, 'me' => 5, 'loved' => false],
        'none' => ['other' => null, 'me' => null, 'loved' => false],
    ];
    private const int ME = 2;

    private const int OTHER = 99;

    /** @var array<string, array<string, int>> ids by type and label */
    private static array $ids = [];

    /**
     * @return array<string, array{string, string, string}> type, rule, operator
     */
    public static function rules(): array
    {
        $cases = [];
        $rules = ['song' => ['other_user', 'other_user_album', 'other_user_artist'], 'album' => ['other_user'], 'album_disk' => ['other_user'], 'artist' => ['other_user']];
        foreach ($rules as $type => $names) {
            foreach ($names as $rule) {
                foreach (['love', '5star', '4star', '3star', '2star', '1star', 'unrated', '4starplus', '3starplus', '2starplus'] as $operator) {
                    $cases[sprintf('%s %s %s', $type, $rule, $operator)] = [$type, $rule, $operator];
                }
            }
        }

        return $cases;
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        foreach (self::ITEMS as $label => $data) {
            $artist = self::insert('artist', ['name' => $label]);
            $album  = self::insert('album', ['name' => $label, 'album_artist' => $artist, 'catalog' => $catalog]);
            $disk   = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => $catalog]);
            $song   = self::insert('song', ['file' => '/' . $label . '.mp3', 'catalog' => $catalog, 'album' => $album, 'album_disk' => $disk, 'artist' => $artist, 'title' => $label, 'enabled' => 1]);
            foreach (['artist' => $artist, 'album' => $album, 'album_disk' => $disk, 'song' => $song] as $type => $id) {
                self::$ids[$type][$label] = $id;
                foreach ([self::OTHER => $data['other'], self::ME => $data['me']] as $user => $stars) {
                    if ($stars !== null) {
                        self::insert('rating', ['user' => $user, 'object_type' => $type, 'object_id' => $id, 'rating' => $stars, 'date' => 1]);
                    }
                }

                if ($data['loved']) {
                    self::insert('user_flag', ['user' => self::OTHER, 'object_type' => $type, 'object_id' => $id, 'date' => 1]);
                }
            }
        }
    }

    #[DataProvider('rules')]
    public function testItReadsTheOtherUsersRatingsAndLoves(string $type, string $rule, string $operator): void
    {
        $expected = [];
        foreach (self::ITEMS as $label => $data) {
            $stars = $data['other'];
            $holds = match ($operator) {
                'love' => $data['loved'],
                'unrated' => $stars === null,
                '4starplus' => $stars !== null && $stars >= 4,
                '3starplus' => $stars !== null && $stars >= 3,
                '2starplus' => $stars !== null && $stars >= 2,
                default => $stars === (int) $operator[0],
            };
            if ($holds) {
                $expected[] = self::$ids[$type][$label];
            }
        }

        $got = array_values(array_unique($this->search($type, $rule, $operator, (string) self::OTHER)));

        $this->assertEqualsCanonicalizing($expected, $got);
    }
}

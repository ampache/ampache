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
 * The played/skipped ratio is plays per 100 skips; a song never skipped counts its skips as 1, so it is not hidden.
 */
class PlaySkipRatioDatabaseTest extends SearchDatabaseTestCase
{
    /** @var array<string, array{int, int}> plays and skips by label */
    private const array SONGS = ['untouched' => [0, 0], 'played' => [5, 0], 'even' => [4, 4], 'skippy' => [1, 4]];

    /** @var array<string, int> song ids by label */
    private static array $songs = [];

    /**
     * @return array<string, array{string, int}>
     */
    public static function operators(): array
    {
        $cases = [];
        foreach (['gt', 'lt', 'equal'] as $operator) {
            foreach ([0, 25, 100, 500] as $input) {
                $cases[$operator . ' ' . $input] = [$operator, $input];
            }
        }

        return $cases;
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $artist  = self::insert('artist', ['name' => 'Artist']);
        $album   = self::insert('album', ['name' => 'Album', 'album_artist' => $artist, 'catalog' => $catalog]);
        foreach (self::SONGS as $label => [$plays, $skips]) {
            self::$songs[$label] = self::insert('song', ['file' => '/' . $label . '.mp3', 'catalog' => $catalog, 'album' => $album, 'artist' => $artist, 'title' => $label, 'enabled' => 1, 'total_count' => $plays, 'total_skip' => $skips]);
        }
    }

    #[DataProvider('operators')]
    public function testASongNeverSkippedHasARatio(string $operator, int $input): void
    {
        $expected = [];
        foreach (self::SONGS as $label => [$plays, $skips]) {
            $ratio = (float) ($plays / max($skips, 1) * 100);
            $holds = match ($operator) {
                'gt' => $ratio > $input,
                'lt' => $ratio < $input,
                default => $ratio === (float) $input,
            };
            if ($holds) {
                $expected[] = self::$songs[$label];
            }
        }

        $this->assertEqualsCanonicalizing($expected, array_values(array_unique($this->search('song', 'play_skip_ratio', $operator, (string) $input))));
    }
}

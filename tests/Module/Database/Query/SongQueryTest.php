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

namespace Ampache\Module\Database\Query;

use PHPUnit\Framework\TestCase;

class SongQueryTest extends TestCase
{
    /**
     * Sorting by artist alone fell back to id/import order within an artist, so two songs by the same artist
     * never read alphabetically (ampache/ampache#1910)
     */
    public function testArtistSortUsesTitleAsTheSecondaryKey(): void
    {
        $query = new Query(0, false);

        $sql = (new SongQuery())->get_sql_sort($query, 'artist', 'ASC');

        self::assertSame('`artist`.`name` ASC, `song`.`title` ,', $sql);
    }

    public function testPlayedByFilterSelectsSongsTheUserPlayed(): void
    {
        $query = new Query(0, false);
        $query->set_filter('played_by', 7);

        $sql = (new SongQuery())->get_sql_filter($query, 'played_by', 7);

        self::assertStringContainsString("`object_type` = 'song'", $sql);
        self::assertStringContainsString('AND `user` = 7', $sql);
    }

    public function testPlayedFilterTakesOneOrZero(): void
    {
        $query = new Query(0, false);
        $song  = new SongQuery();

        self::assertSame(' `song`.`last_played` > 0 AND ', $song->get_sql_filter($query, 'played', 1));
        self::assertSame(' COALESCE(`song`.`last_played`, 0) = 0 AND ', $song->get_sql_filter($query, 'played', 0));
        self::assertSame('', $song->get_sql_filter($query, 'played', 5));
    }

    public function testPlaySortsCountOnlyThePlaysTheFiltersSelect(): void
    {
        $query = new Query(0, false);
        $query->set_filter('played_by', 7);
        $query->set_filter('played_gt', 1700000000);

        $sql = (new SongQuery())->get_sql_sort($query, 'play_count', 'DESC');

        self::assertStringContainsString('COUNT(*)', $sql);
        self::assertStringContainsString('`object_count`.`user` = 7', $sql);
        self::assertStringContainsString('`object_count`.`date` >= 1700000000', $sql);
    }

    public function testPlaySortsReadTheSongTotalsWhenNothingNarrowsThePlays(): void
    {
        $query = new Query(0, false);
        $song  = new SongQuery();

        self::assertSame('`song`.`last_played` DESC,', $song->get_sql_sort($query, 'play_date', 'DESC'));
        self::assertSame('`song`.`total_count` DESC,', $song->get_sql_sort($query, 'play_count', 'DESC'));
    }
}

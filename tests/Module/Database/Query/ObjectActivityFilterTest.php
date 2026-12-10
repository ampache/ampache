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

class ObjectActivityFilterTest extends TestCase
{
    public function testAPlaylistIsPlayedOnlyThroughItsHistory(): void
    {
        $query = new Query(0, false);

        self::assertStringContainsString("`playlist`.`id` IN (SELECT `object_id` FROM `object_count` WHERE `object_type` = 'playlist'", PlayHistoryFilter::filter($query, 'played', 1, 'playlist', 'playlist'));
        self::assertStringContainsString('`playlist`.`id` NOT IN', PlayHistoryFilter::filter($query, 'played', 0, 'playlist', 'playlist'));
        self::assertStringContainsString('COUNT(*)', PlayHistoryFilter::sort($query, 'play_count', 'playlist', 'playlist'));
    }

    public function testFlagDateSortsByTheLatestSelectedFlag(): void
    {
        $query = new Query(0, false);
        $query->set_filter('flagged_by', 7);
        $query->set_filter('flagged_gt', 1700000000);

        $sql = ObjectActivityFilter::sort($query, 'flag_date', 'song', 'song', 'DESC');

        self::assertStringContainsString('MAX(`user_flag`.`date`)', $sql);
        self::assertStringContainsString('`user_flag`.`user` = 7', $sql);
        self::assertStringContainsString('`user_flag`.`date` >= 1700000000', $sql);
        self::assertStringEndsWith(' DESC', $sql);
    }

    public function testFlaggedByNarrowsToOneUser(): void
    {
        $query = new Query(0, false);
        $query->set_filter('flagged', 1);
        $query->set_filter('flagged_by', 7);

        $sql = ObjectActivityFilter::filter($query, 'flagged', 1, 'album', 'album');

        self::assertStringContainsString("`object_type` = 'album' AND `user` = 7", $sql);
        self::assertSame('', ObjectActivityFilter::filter($query, 'flagged_by', 0, 'album', 'album'));
    }

    public function testFlaggedTakesOneOrZero(): void
    {
        $query = new Query(0, false);

        $flagged = ObjectActivityFilter::filter($query, 'flagged', 1, 'song', 'song');
        $never   = ObjectActivityFilter::filter($query, 'flagged', '0', 'song', 'song');

        self::assertStringContainsString('`song`.`id` IN (SELECT `object_id` FROM `user_flag`', $flagged);
        self::assertStringContainsString('`song`.`id` NOT IN (SELECT `object_id` FROM `user_flag`', $never);
        self::assertSame('', ObjectActivityFilter::filter($query, 'flagged', 2, 'song', 'song'));
        self::assertSame('', ObjectActivityFilter::filter($query, 'flagged', '', 'song', 'song'));
    }

    public function testRatedReadsTheRatingTable(): void
    {
        $query = new Query(0, false);

        self::assertStringContainsString('FROM `rating`', ObjectActivityFilter::filter($query, 'rated', 1, 'artist', 'artist'));
        self::assertStringContainsString('FROM `rating`', ObjectActivityFilter::filter($query, 'rated_by', 4, 'artist', 'artist'));
        self::assertSame('', ObjectActivityFilter::filter($query, 'unknown', 1, 'artist', 'artist'));
    }

    public function testRatedWindowIsBoundedOnBothEnds(): void
    {
        $query = new Query(0, false);
        $query->set_filter('rated_gt', 100);
        $query->set_filter('rated_lt', 200);

        $sql = ObjectActivityFilter::filter($query, 'rated', 1, 'song', 'song');

        self::assertStringContainsString('`date` >= 100', $sql);
        self::assertStringContainsString('`date` <= 200', $sql);
    }

    public function testRatingAvgBreaksTiesOnTheLatestRatingThenTheVoterCount(): void
    {
        $query = new Query(0, false);

        $sql = ObjectActivityFilter::sort($query, 'rating_avg', 'album', 'album', 'ASC');

        self::assertStringContainsString('ROUND(AVG(`rating`.`rating`), 2)', $sql);
        self::assertStringContainsString('MAX(`rating`.`date`)', $sql);
        self::assertStringContainsString('COUNT(`rating`.`user`)', $sql);
        self::assertSame(3, substr_count($sql, ' ASC'));
        self::assertSame('', ObjectActivityFilter::sort($query, 'name', 'album', 'album', 'ASC'));
    }
}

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

class PlayHistoryFilterTest extends TestCase
{
    public function testAnAlbumDiskIsCountedThroughItsSongs(): void
    {
        $query = new Query(0, false);
        $query->set_filter('played_by', 7);

        $filter = PlayHistoryFilter::filter($query, 'played_by', 7, 'album_disk', 'album', '`album_disk`.`album_id`');
        $sort   = PlayHistoryFilter::sort($query, 'play_date', 'album_disk', 'album', '`album_disk`.`album_id`');

        self::assertStringContainsString("`object_count`.`object_type` = 'song'", $filter);
        self::assertStringContainsString('`song`.`disk` = `album_disk_plays`.`disk`', $filter);
        self::assertStringContainsString('MAX(`object_count`.`date`)', $sort);
        self::assertStringContainsString('`song`.`disk` = `album_disk`.`disk`', $sort);
    }

    public function testFilterSelectsTheObjectsThePlaysBelongTo(): void
    {
        $query = new Query(0, false);
        $query->set_filter('played_by', 7);

        $sql = PlayHistoryFilter::filter($query, 'played_by', 7, 'video', 'video');

        self::assertStringContainsString('`video`.`id` IN (SELECT `object_id` FROM `object_count`', $sql);
        self::assertStringContainsString("`object_type` = 'video'", $sql);
        self::assertStringContainsString('AND `user` = 7', $sql);
    }

    public function testPlayedFilterIgnoresAnyOtherValue(): void
    {
        $query = new Query(0, false);

        self::assertSame('', PlayHistoryFilter::filter($query, 'played', 2, 'song', 'song'));
        self::assertSame('', PlayHistoryFilter::filter($query, 'played', '', 'song', 'song'));
    }

    public function testPlayedFilterSplitsPlayedFromNeverPlayed(): void
    {
        $query = new Query(0, false);

        self::assertSame(' `podcast_episode`.`last_played` > 0 AND ', PlayHistoryFilter::filter($query, 'played', 1, 'podcast_episode', 'podcast_episode'));
        self::assertSame(' `podcast_episode`.`last_played` > 0 AND ', PlayHistoryFilter::filter($query, 'played', '1', 'podcast_episode', 'podcast_episode'));
        self::assertSame(' COALESCE(`podcast_episode`.`last_played`, 0) = 0 AND ', PlayHistoryFilter::filter($query, 'played', 0, 'podcast_episode', 'podcast_episode'));
    }

    public function testSortCountsOnlyThePlaysTheFiltersSelect(): void
    {
        $query = new Query(0, false);
        $query->set_filter('played_by', 7);
        $query->set_filter('played_gt', 1700000000);

        $sql = PlayHistoryFilter::sort($query, 'play_count', 'artist', 'artist');

        self::assertStringContainsString('COUNT(*)', $sql);
        self::assertStringContainsString('`object_count`.`object_id` = `artist`.`id`', $sql);
        self::assertStringContainsString('`object_count`.`user` = 7', $sql);
        self::assertStringContainsString('`object_count`.`date` >= 1700000000', $sql);
    }

    public function testSortReadsTheRowTotalsWhenNothingNarrowsThePlays(): void
    {
        $query = new Query(0, false);

        self::assertSame('`album`.`last_played`', PlayHistoryFilter::sort($query, 'play_date', 'album', 'album'));
        self::assertSame('`album`.`total_count`', PlayHistoryFilter::sort($query, 'play_count', 'album', 'album'));
        self::assertSame('', PlayHistoryFilter::sort($query, 'name', 'album', 'album'));
    }

    public function testUnplayedIsPlayedWithTheValueReversed(): void
    {
        $query = new Query(0, false);

        self::assertSame(
            PlayHistoryFilter::filter($query, 'played', 0, 'album', 'album'),
            PlayHistoryFilter::filter($query, 'unplayed', 1, 'album', 'album')
        );
        self::assertSame(
            PlayHistoryFilter::filter($query, 'played', 1, 'album', 'album'),
            PlayHistoryFilter::filter($query, 'unplayed', 0, 'album', 'album')
        );
        self::assertSame('', PlayHistoryFilter::filter($query, 'unplayed', 3, 'album', 'album'));
        self::assertSame('', PlayHistoryFilter::filter($query, 'unplayed', '', 'album', 'album'));
    }
}

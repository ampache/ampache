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

namespace Ampache\Module\Database\Search;

use Ampache\Config\AmpConfig;
use PHPUnit\Framework\TestCase;

class RatingFilterTest extends TestCase
{
    public function testACallerCanNameTheColumn(): void
    {
        $this->enable(1);

        self::assertStringStartsWith('`song`.`id` NOT IN', RatingFilter::condition('song', 7));
        self::assertStringStartsWith('`x`.`y` NOT IN', RatingFilter::condition('song', 7, '`x`.`y`'));
    }

    public function testADiskReadsTheRatingOfItsAlbum(): void
    {
        $this->enable(1);

        self::assertSame(
            "`album_disk`.`album_id` NOT IN (SELECT `object_id` FROM `rating` WHERE `rating`.`object_type` = 'album' AND `rating`.`rating` <= 1 AND `rating`.`user` = 7)",
            RatingFilter::condition('album_disk', 7)
        );
    }

    public function testConditionHidesWhatTheViewerRatedAtOrBelowTheMinimum(): void
    {
        $this->enable(2);

        self::assertSame(
            "`artist`.`id` NOT IN (SELECT `object_id` FROM `rating` WHERE `rating`.`object_type` = 'artist' AND `rating`.`rating` <= 2 AND `rating`.`user` = 7)",
            RatingFilter::condition('artist', 7)
        );
    }

    public function testConditionIsEmptyForAnUnknownViewer(): void
    {
        $this->enable(2);

        self::assertSame('', RatingFilter::condition('album', null));
        self::assertSame('', RatingFilter::condition('album', -1));
    }

    public function testConditionIsEmptyForATypeWithNoRating(): void
    {
        $this->enable(2);

        self::assertSame('', RatingFilter::condition('playlist', 7));
    }

    public function testConditionIsEmptyWhenTheFilterIsOff(): void
    {
        AmpConfig::set('rating_browse_filter', false, true);
        AmpConfig::set('rating_browse_minimum_stars', 2, true);

        self::assertSame('', RatingFilter::condition('album', 7));
    }

    protected function tearDown(): void
    {
        AmpConfig::set('rating_browse_filter', false, true);
        AmpConfig::set('rating_browse_minimum_stars', 0, true);
    }

    private function enable(int $stars): void
    {
        AmpConfig::set('rating_browse_filter', true, true);
        AmpConfig::set('rating_browse_minimum_stars', $stars, true);
    }
}

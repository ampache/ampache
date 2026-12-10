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
use ReflectionProperty;

class PlayHistoryCountLimitTest extends TestCase
{
    public function testAPlayHistoryTotalAtTheLimitIsMarkedAsCapped(): void
    {
        $query = new Query(0, false);
        $query->set_type('play_history');

        $query->set_total(PlayHistoryQuery::COUNT_LIMIT - 1);
        self::assertFalse($query->is_total_capped());

        $query->set_total(PlayHistoryQuery::COUNT_LIMIT);
        self::assertTrue($query->is_total_capped());
    }

    public function testCountingAllLiftsTheCap(): void
    {
        $query = new Query(0, false);
        $query->set_type('play_history');
        // the filter is written to the state directly because setting one rebuilds the viewer's SQL, which needs a session
        $state                         = new ReflectionProperty(Query::class, '_state');
        $values                        = $state->getValue($query);
        $values['filter']['count_all'] = 1;
        $state->setValue($query, $values);
        $query->set_total(PlayHistoryQuery::COUNT_LIMIT);

        self::assertFalse($query->is_total_capped());
    }

    public function testOtherTypesAreNeverCapped(): void
    {
        $query = new Query(0, false);
        $query->set_type('song');
        $query->set_total(PlayHistoryQuery::COUNT_LIMIT * 5);

        self::assertFalse($query->is_total_capped());
    }
}

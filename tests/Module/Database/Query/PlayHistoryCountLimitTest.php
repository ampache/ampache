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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

class PlayHistoryCountLimitTest extends TestCase
{
    /**
     * @return array<string, array{array<string, int|string>, bool}>
     */
    public static function forcedIndexCases(): array
    {
        return [
            'type and kind' => [['object_type' => 'song', 'count_type' => 'stream'], true],
            'no type' => [['count_type' => 'stream'], false],
            'no kind' => [['object_type' => 'song'], false],
            'one user' => [['object_type' => 'song', 'count_type' => 'stream', 'user' => 5], false],
            'one object' => [['object_type' => 'song', 'count_type' => 'stream', 'object_id' => 9], false],
        ];
    }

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

    /**
     * @param array<string, int|string> $filters
     */
    #[DataProvider('forcedIndexCases')]
    public function testTheDateIndexIsForcedForOneTypeOfOneKindOfPlay(array $filters, bool $forced): void
    {
        $query = new Query(0, false);
        $query->set_type('play_history');
        $state                      = new ReflectionProperty(Query::class, '_state');
        $values                     = $state->getValue($query);
        $values['filter']           = $filters;
        $state->setValue($query, $values);

        $sql = (new ReflectionMethod(Query::class, '_get_base_sql'))->invoke($query);

        self::assertSame($forced, str_contains((string) $sql, 'FORCE INDEX (`object_count_idx_count_type_date_id`)'));
    }
}

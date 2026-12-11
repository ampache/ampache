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

use Ampache\DatabaseTestCase;
use Ampache\Module\Database\Query\PlayHistoryQuery;

final class TopObjectIdsDatabaseTest extends DatabaseTestCase
{
    public function testAListThatFillsIsNotComplete(): void
    {
        $result = PlayHistoryQuery::topObjectIds(1, 'song', 2);

        $this->assertSame([10, 30], $result['ids']);
        $this->assertFalse($result['complete']);
    }

    public function testItIgnoresOtherUsersTypesAndSkips(): void
    {
        $this->assertSame([40], PlayHistoryQuery::topObjectIds(2, 'song', 10)['ids']);
        $this->assertSame([60], PlayHistoryQuery::topObjectIds(1, 'album', 10)['ids']);
    }

    public function testOnlyPlaysInsideTheDateWindowAreCounted(): void
    {
        $this->assertSame([30, 10, 20], PlayHistoryQuery::topObjectIds(1, 'song', 10, 200)['ids']);
        $this->assertSame([10, 20], PlayHistoryQuery::topObjectIds(1, 'song', 10, 0, 250)['ids']);
        $this->assertSame([20], PlayHistoryQuery::topObjectIds(1, 'song', 10, 150, 250)['ids']);
    }

    public function testTheMostPlayedComeFirstAndTiesGoByIdAscending(): void
    {
        $result = PlayHistoryQuery::topObjectIds(1, 'song', 10);

        $this->assertSame([10, 30, 20], $result['ids']);
        $this->assertTrue($result['complete']);
    }

    protected function setUp(): void
    {
        self::$pdo->exec('DELETE FROM `object_count`');
        // user 1 played 10 and 30 three times and 20 twice; skips, other types and other users are ignored
        $plays = [
            [1, 'song', 10, 100, 'stream'],
            [1, 'song', 20, 200, 'stream'],
            [1, 'song', 10, 300, 'stream'],
            [1, 'song', 20, 310, 'stream'],
            [1, 'song', 10, 320, 'stream'],
            [1, 'song', 30, 400, 'stream'],
            [1, 'song', 30, 410, 'stream'],
            [1, 'song', 30, 420, 'stream'],
            [1, 'song', 50, 450, 'skip'],
            [1, 'album', 60, 460, 'stream'],
            [2, 'song', 40, 500, 'stream'],
        ];
        foreach ($plays as [$user, $type, $id, $date, $countType]) {
            self::insert('object_count', ['object_type' => $type, 'object_id' => $id, 'date' => $date, 'user' => $user, 'agent' => 'test', 'count_type' => $countType]);
        }
    }
}

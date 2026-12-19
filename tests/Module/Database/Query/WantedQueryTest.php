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

class WantedQueryTest extends TestCase
{
    public function testAnUnknownSortAddsNothing(): void
    {
        static::assertSame('', (new WantedQuery())->get_sql_sort($this->createMock(Query::class), 'nope', 'ASC'));
    }

    public function testItFiltersByUserAndStatus(): void
    {
        $subject = new WantedQuery();
        $query   = $this->createMock(Query::class);

        static::assertSame(' `wanted`.`user` = 3 AND ', $subject->get_sql_filter($query, 'user', '3'));
        static::assertSame(' `wanted`.`accepted` = 2 AND ', $subject->get_sql_filter($query, 'wanted_status', 2));
        static::assertSame('', $subject->get_sql_filter($query, 'unknown', 1));
    }

    public function testItSortsByTheArtistName(): void
    {
        $sql = (new WantedQuery())->get_sql_sort($this->createMock(Query::class), 'artist', 'ASC');

        static::assertStringContainsString('SELECT `artist`.`name` FROM `artist`', $sql);
        static::assertStringEndsWith('ASC,', $sql);
    }

    public function testItSortsByTheDateTheReleaseWasAdded(): void
    {
        $subject = new WantedQuery();

        static::assertSame('`wanted`.`date` DESC,', $subject->get_sql_sort($this->createMock(Query::class), 'date', 'DESC'));
        static::assertContains('date', $subject->get_sorts());
    }
}

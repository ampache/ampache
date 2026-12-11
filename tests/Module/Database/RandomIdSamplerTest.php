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

namespace Ampache\Module\Database;

use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class RandomIdSamplerTest extends TestCase
{
    private DatabaseConnectionInterface&MockObject $connection;
    private RandomIdSampler $subject;

    public function testAPoolNoBiggerThanTheLimitIsReturnedWhole(): void
    {
        $this->connection->method('fetchRow')->willReturn(['min_id' => 1, 'max_id' => 16]);
        $this->connection->method('fetchOne')->willReturn(false);
        $this->connection->expects(self::once())
            ->method('query')
            ->with('SELECT `id` FROM `song` WHERE 1=1 ORDER BY RAND() LIMIT 25')
            ->willReturn($this->idsResult(range(1, 16)));

        $ids = $this->subject->sample('song', 'id', 'WHERE 1=1', [], 25);

        sort($ids);
        self::assertSame(range(1, 16), $ids);
    }

    public function testBoundParametersAreForwardedToTheProbes(): void
    {
        $this->connection->expects(self::once())
            ->method('fetchRow')
            ->with(self::stringContains('SELECT MIN(`id`) AS `min_id`, MAX(`id`) AS `max_id` FROM `song`'))
            ->willReturn(['min_id' => 5, 'max_id' => 5]);

        $this->connection->expects(self::once())
            ->method('fetchOne')
            ->with(self::anything(), [42, 5])
            ->willReturn(5);

        self::assertSame([5], $this->subject->sample('song', 'id', 'WHERE `catalog` = ?', [42], 1));
    }

    public function testDuplicateProbeHitsAreNotDoubleCountedSoTheDatabaseFillsTheRest(): void
    {
        $this->connection->method('fetchRow')->willReturn(['min_id' => 1, 'max_id' => 1]);
        $this->connection->method('fetchOne')->willReturn(1);
        $this->connection->expects(self::once())
            ->method('query')
            ->with('SELECT `id` FROM `song` WHERE 1=1 ORDER BY RAND() LIMIT 2')
            ->willReturn($this->idsResult([1, 2]));

        self::assertSame([1, 2], $this->subject->sample('song', 'id', 'WHERE 1=1', [], 2));
    }

    public function testGivesUpAndReturnsNothingWhenNothingMatches(): void
    {
        $this->connection->method('fetchRow')->willReturn(['min_id' => 1, 'max_id' => 1000000]);
        $this->connection->method('fetchOne')->willReturn(false);
        $this->connection->method('query')->willReturn($this->idsResult([]));

        self::assertSame([], $this->subject->sample('song', 'id', 'WHERE 1=1', [], 5));
    }

    public function testLimitOfZeroReturnsNothingWithoutQuerying(): void
    {
        $this->connection->expects(self::never())->method('fetchRow');
        $this->connection->expects(self::never())->method('fetchOne');
        $this->connection->expects(self::never())->method('query');

        self::assertSame([], $this->subject->sample('song', 'id', 'WHERE 1=1', [], 0));
    }

    public function testNoRowsAtAllReturnsEmpty(): void
    {
        $this->connection->method('fetchRow')->willReturn(false);

        self::assertSame([], $this->subject->sample('song', 'id', 'WHERE 1=1', [], 5));
    }

    public function testProbesTheRangeReturnedByMinMaxWhenTheProbesFillTheLimit(): void
    {
        $this->connection->method('fetchRow')->willReturn(['min_id' => 10, 'max_id' => 12]);
        $this->connection->expects(self::never())->method('query');

        $probeResults = [10, 11, 12];
        $this->connection->method('fetchOne')
            ->willReturnCallback(function (string $sql) use (&$probeResults) {
                self::assertStringContainsString('SELECT `id` FROM `song` WHERE 1=1 AND `id` = ? LIMIT 1', $sql);

                return array_shift($probeResults);
            });

        $result = $this->subject->sample('song', 'id', 'WHERE 1=1', [], 3);

        sort($result);
        self::assertSame([10, 11, 12], $result);
    }

    public function testTheBoundsDoNotCarryTheFilter(): void
    {
        $this->connection->expects(self::once())
            ->method('fetchRow')
            ->with(self::logicalNot(self::stringContains('WHERE')))
            ->willReturn(['min_id' => 1, 'max_id' => 1]);
        $this->connection->method('fetchOne')->willReturn(1);

        $this->subject->sample('song', 'id', 'WHERE `catalog` IN (1,2)', [], 1);
    }

    protected function setUp(): void
    {
        $this->connection  = $this->createMock(DatabaseConnectionInterface::class);
        $this->subject     = new RandomIdSampler($this->connection);
    }

    /**
     * @param list<int> $ids
     */
    private function idsResult(array $ids): PDOStatement
    {
        $result = $this->createMock(PDOStatement::class);
        $result->method('fetchColumn')->willReturnOnConsecutiveCalls(...[...$ids, false]);

        return $result;
    }
}

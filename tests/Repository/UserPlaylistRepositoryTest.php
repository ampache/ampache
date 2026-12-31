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

namespace Ampache\Repository;

use Ampache\Module\Database\DatabaseConnectionInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class UserPlaylistRepositoryTest extends TestCase
{
    private DatabaseConnectionInterface&MockObject $connection;
    private UserPlaylistRepository $subject;

    public function testGetClientByIdIsNullForAnUnknownQueue(): void
    {
        $this->connection->method('fetchOne')->willReturn(false);

        static::assertNull($this->subject->getClientById(3, 99));
    }

    public function testGetClientByIdOnlyFindsAQueueOfThatUser(): void
    {
        $this->connection->expects(static::once())
            ->method('fetchOne')
            ->with('SELECT `client` FROM `user_playlist_queue` WHERE `user` = ? AND `id` = ?', [3, 12])
            ->willReturn('Desk');

        static::assertSame('Desk', $this->subject->getClientById(3, 12));
    }

    public function testGetQueueIdCreatesTheIdOnFirstUseAndReadsItBack(): void
    {
        $this->connection->expects(static::once())
            ->method('query')
            ->with('INSERT IGNORE INTO `user_playlist_queue` (`user`, `client`) VALUES (?, ?)', [3, 'My Phone/1']);
        $this->connection->expects(static::exactly(2))
            ->method('fetchOne')
            ->with('SELECT `id` FROM `user_playlist_queue` WHERE `user` = ? AND `client` = ?', [3, 'My Phone/1'])
            ->willReturn(false, '12');

        static::assertSame(12, $this->subject->getQueueId(3, 'My Phone/1'));
    }

    public function testGetQueueIdOnlyReadsAnExistingId(): void
    {
        // reading a queue must not write to the database
        $this->connection->expects(static::never())
            ->method('query');
        $this->connection->expects(static::once())
            ->method('fetchOne')
            ->willReturn('12');

        static::assertSame(12, $this->subject->getQueueId(3, 'My Phone/1'));
    }

    protected function setUp(): void
    {
        $this->connection = $this->createMock(DatabaseConnectionInterface::class);
        $this->subject    = new UserPlaylistRepository($this->connection);
    }
}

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

namespace Ampache\Module\Api\Method\Api8;

use Ampache\Config\ConfigContainerInterface;
use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;

class GetArt8MethodTest extends MockeryTestCase
{
    public function testHandleRefusesThePrivateArtOfAnotherUsersPlaylist(): void
    {
        $modelFactory = $this->mock(ModelFactoryInterface::class);
        $user         = $this->mock(User::class);
        $playlist     = $this->mock(Playlist::class);

        $modelFactory->expects('createPlaylist')->with(42)->andReturn($playlist);
        $playlist->allows('isNew')->andReturnFalse();
        $playlist->expects('isVisible')->with($user)->andReturnFalse();

        $subject = new GetArt8Method($this->mock(ConfigContainerInterface::class), $modelFactory);

        $this->expectException(ResultEmptyException::class);

        $subject->handle(
            $this->mock(GatekeeperInterface::class),
            $this->mock(ResponseInterface::class),
            $this->mock(ApiOutputInterface::class),
            ['filter' => '42', 'type' => 'playlist'],
            $user,
            8
        );
    }
}

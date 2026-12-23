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

use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\Model\PlaylistFolder;
use Ampache\Repository\Model\User;
use Ampache\Repository\PlaylistFolderRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class PlaylistFolderAdd8MethodTest extends MockeryTestCase
{
    public function testHandleHoldsAHugeSortOrderToTheColumnRange(): void
    {
        $response = $this->mock(ResponseInterface::class);
        $output   = $this->mock(ApiOutputInterface::class);
        $user     = $this->mock(User::class);
        $stream   = $this->mock(StreamInterface::class);

        $repository = $this->mock(PlaylistFolderRepositoryInterface::class);
        $repository->shouldReceive('place')
            ->with($user, 4, 'playlist', PlaylistFolder::ROOT, 2147483647)
            ->once()
            ->andReturnTrue();

        $output->shouldReceive('success')->with(8, 'playlist folder updated')->once()->andReturn('ok');
        $response->shouldReceive('getBody')->andReturn($stream);
        $stream->shouldReceive('write')->with('ok')->once();

        self::assertSame(
            $response,
            new PlaylistFolderAdd8Method($repository)->handle(
                $this->mock(GatekeeperInterface::class),
                $response,
                $output,
                ['id' => '4', 'type' => 'playlist', 'sort_order' => '99999999999', 'api_format' => 'json', 'auth' => 'some-auth'],
                $user,
                8
            )
        );
    }
}

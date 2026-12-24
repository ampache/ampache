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
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class PlaylistRemove8MethodTest extends MockeryTestCase
{
    public function testHandleRefusesARequestThatNamesNothingToRemove(): void
    {
        $user     = $this->mock(User::class);
        $playlist = $this->mock(Playlist::class);
        $playlist->shouldReceive('has_collaborate')->with($user)->andReturnTrue();
        $playlist->shouldReceive('isNew')->andReturnFalse();
        $playlist->shouldNotReceive('delete_all');
        $playlist->shouldNotReceive('delete_song');

        $factory = $this->mock(ModelFactoryInterface::class);
        $factory->shouldReceive('createPlaylist')->with(5)->andReturn($playlist);

        $this->expectException(RequestParamMissingException::class);
        $this->expectExceptionMessage('Bad Request: id');

        (new PlaylistRemove8Method($factory))->handle(
            $this->mock(GatekeeperInterface::class),
            $this->mock(ResponseInterface::class),
            $this->mock(ApiOutputInterface::class),
            ['filter' => '5', 'api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            8
        );
    }

    public function testHandleRemovesOnlyTheItemOfTheNamedType(): void
    {
        $user     = $this->mock(User::class);
        $output   = $this->mock(ApiOutputInterface::class);
        $response = $this->mock(ResponseInterface::class);
        $stream   = $this->mock(StreamInterface::class);
        $playlist = $this->mock(Playlist::class);
        $playlist->shouldReceive('has_collaborate')->with($user)->andReturnTrue();
        $playlist->shouldReceive('isNew')->andReturnFalse();
        $playlist->shouldReceive('has_item')->with(21, null, 'video')->once()->andReturnTrue();
        $playlist->shouldReceive('delete_song')->with(21, 'video')->once();
        $playlist->shouldReceive('regenerate_track_numbers')->once();

        $factory = $this->mock(ModelFactoryInterface::class);
        $factory->shouldReceive('createPlaylist')->with(5)->andReturn($playlist);

        $output->shouldReceive('success')->with(8, 'song removed from playlist')->once()->andReturn('ok');
        $response->shouldReceive('getBody')->andReturn($stream);
        $stream->shouldReceive('write')->with('ok')->once();

        self::assertSame(
            $response,
            (new PlaylistRemove8Method($factory))->handle(
                $this->mock(GatekeeperInterface::class),
                $response,
                $output,
                ['filter' => '5', 'id' => '21', 'object_type' => 'video', 'api_format' => 'json', 'auth' => 'some-auth'],
                $user,
                8
            )
        );
    }
}

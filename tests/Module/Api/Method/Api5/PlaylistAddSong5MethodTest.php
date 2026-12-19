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
 */

namespace Ampache\Module\Api\Method\Api5;

use Ampache\Config\ConfigContainerInterface;
use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\Exception\AccessFailedException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

class PlaylistAddSong5MethodTest extends MockeryTestCase
{
    public function testHandleAnswersAMissingPlaylistAsAnAccessFailure(): void
    {
        $playlist = $this->mock(Playlist::class);
        $playlist->shouldReceive('isNew')->andReturnTrue();
        $playlist->shouldNotReceive('add_songs');
        $modelFactory = $this->mock(ModelFactoryInterface::class);
        $modelFactory->shouldReceive('createPlaylist')->with(5)->once()->andReturn($playlist);

        $this->expectException(AccessFailedException::class);
        $this->expectExceptionMessage('Require: 100');

        (new PlaylistAddSong5Method(
            $this->mock(ConfigContainerInterface::class),
            $modelFactory,
            $this->mock(StreamFactoryInterface::class)
        ))->handle(
            $this->mock(GatekeeperInterface::class),
            $this->mock(ResponseInterface::class),
            $this->mock(ApiOutputInterface::class),
            ['filter' => '5', 'song' => '9', 'api_format' => 'json', 'auth' => 'some-auth'],
            $this->mock(User::class),
            5
        );
    }
}

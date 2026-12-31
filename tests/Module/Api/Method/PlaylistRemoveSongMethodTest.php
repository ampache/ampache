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

namespace Ampache\Module\Api\Method;

use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\Exception\AccessFailedException;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;

class PlaylistRemoveSongMethodTest extends MockeryTestCase
{
    /**
     * @return array<string, array{0: int, 1: class-string<\Throwable>}>
     */
    public static function missingPlaylistProvider(): array
    {
        return [
            'api5' => [5, AccessFailedException::class],
            'api6' => [6, AccessFailedException::class],
            'api8' => [8, ResultEmptyException::class],
        ];
    }

    /**
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider(methodName: 'missingPlaylistProvider')]
    public function testHandleThrowsIfThePlaylistDoesNotExist(int $apiVersion, string $exception): void
    {
        $playlist = $this->mock(Playlist::class);
        $playlist->shouldReceive('isNew')->andReturnTrue();
        $playlist->shouldNotReceive('delete_song');
        $modelFactory = $this->mock(ModelFactoryInterface::class);
        $modelFactory->shouldReceive('createPlaylist')->with(5)->once()->andReturn($playlist);

        $this->expectException($exception);

        (new PlaylistRemoveSongMethod($modelFactory))->handle(
            $this->mock(GatekeeperInterface::class),
            $this->mock(ResponseInterface::class),
            $this->mock(ApiOutputInterface::class),
            ['filter' => '5', 'song' => '9', 'api_format' => 'json', 'auth' => 'some-auth'],
            $this->mock(User::class),
            $apiVersion
        );
    }
}

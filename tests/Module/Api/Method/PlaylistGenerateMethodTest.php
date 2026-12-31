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

namespace Ampache\Module\Api\Method;

use Ampache\Config\ConfigContainerInterface;
use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\SongRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class PlaylistGenerateMethodTest extends MockeryTestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function missingObjectProvider(): array
    {
        return [
            'album' => ['album'],
            'artist' => ['artist'],
        ];
    }

    #[DataProvider(methodName: 'missingObjectProvider')]
    public function testHandleAnswersEmptyForAnAlbumOrArtistThatDoesNotExist(string $key): void
    {
        $modelFactory = $this->mock(ModelFactoryInterface::class);
        $output       = $this->mock(ApiOutputInterface::class);
        $response     = $this->mock(ResponseInterface::class);
        $stream       = $this->mock(StreamInterface::class);

        $missing = $this->mock(($key === 'album') ? Album::class : Artist::class);
        $missing->shouldReceive('isNew')->andReturnTrue();

        $modelFactory->shouldReceive('createAlbum')->andReturn(($key === 'album') ? $missing : $this->mock(Album::class));
        $modelFactory->shouldReceive('createArtist')->andReturn(($key === 'artist') ? $missing : $this->mock(Artist::class));

        // no search runs, so the whole library cannot come back
        $output->shouldReceive('writeEmpty')->with(8, 'id')->once()->andReturn('empty-result');
        $response->shouldReceive('getBody')->andReturn($stream);
        $stream->shouldReceive('write')->with('empty-result')->once();

        $subject = new PlaylistGenerateMethod(
            $this->mock(ConfigContainerInterface::class),
            $modelFactory,
            $this->mock(SongRepositoryInterface::class)
        );

        $this->assertSame(
            $response,
            $subject->handle(
                $this->mock(GatekeeperInterface::class),
                $response,
                $output,
                [$key => '999999', 'format' => 'id', 'api_format' => 'json', 'auth' => 'some-auth'],
                $this->mock(User::class),
                8
            )
        );
    }
}

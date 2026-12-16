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

namespace Ampache\Module\Api\Method\Api3;

use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Mockery\MockInterface;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;

class UrlToSong3MethodTest extends MockeryTestCase
{
    private const string URL = 'http://localhost/play/index.php?ssid=abc&type=song&oid=666&uid=1';

    private ModelFactoryInterface|MockInterface|null $modelFactory;
    private StreamFactoryInterface|MockInterface|null $streamFactory;
    private ?UrlToSong3Method $subject;

    public function testHandleRefusesASongTheCallerCannotSee(): void
    {
        $song     = $this->mock(Song::class);
        $user     = $this->mock(User::class);
        $response = $this->mock(ResponseInterface::class);
        $output   = $this->mock(ApiOutputInterface::class);
        $stream   = $this->mock(StreamInterface::class);

        // the method ends the output buffer the api application opened
        ob_start();
        $this->modelFactory->shouldReceive('createSong')->with(666)->once()->andReturn($song);
        $song->shouldReceive('isNew')->withNoArgs()->andReturnFalse();
        $song->shouldReceive('isVisible')->with($user)->once()->andReturnFalse();

        $output->shouldReceive('songs')->with(3, [], $user, 'some-auth')->once()->andReturn('songs-result');
        $this->streamFactory->shouldReceive('createStream')->with('songs-result')->once()->andReturn($stream);
        $response->shouldReceive('withBody')->with($stream)->once()->andReturnSelf();

        self::assertSame($response, $this->subject->handle(
            $this->mock(GatekeeperInterface::class),
            $response,
            $output,
            ['url' => self::URL, 'auth' => 'some-auth'],
            $user,
            3
        ));
    }

    public function testHandleReturnsASongTheCallerCanSee(): void
    {
        $song     = $this->mock(Song::class);
        $user     = $this->mock(User::class);
        $response = $this->mock(ResponseInterface::class);
        $output   = $this->mock(ApiOutputInterface::class);
        $stream   = $this->mock(StreamInterface::class);

        // the method ends the output buffer the api application opened
        ob_start();
        $this->modelFactory->shouldReceive('createSong')->with(666)->once()->andReturn($song);
        $song->shouldReceive('isNew')->withNoArgs()->andReturnFalse();
        $song->shouldReceive('isVisible')->with($user)->once()->andReturnTrue();
        $song->shouldReceive('getCatalogId')->withNoArgs()->andReturn(1);
        $user->shouldReceive('getId')->withNoArgs()->andReturn(5);
        $output->shouldReceive('songs')->with(3, [666], $user, 'some-auth')->once()->andReturn('songs-result');
        $this->streamFactory->shouldReceive('createStream')->with('songs-result')->once()->andReturn($stream);
        $response->shouldReceive('withBody')->with($stream)->once()->andReturnSelf();

        self::assertSame($response, $this->subject->handle(
            $this->mock(GatekeeperInterface::class),
            $response,
            $output,
            ['url' => self::URL, 'auth' => 'some-auth'],
            $user,
            3
        ));
    }

    #[Override]
    protected function setUp(): void
    {
        $this->modelFactory  = $this->mock(ModelFactoryInterface::class);
        $this->streamFactory = $this->mock(StreamFactoryInterface::class);

        $this->subject = new UrlToSong3Method($this->streamFactory, $this->modelFactory);
    }
}

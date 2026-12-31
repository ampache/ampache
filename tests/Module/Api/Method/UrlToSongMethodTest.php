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
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Mockery\MockInterface;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class UrlToSongMethodTest extends MockeryTestCase
{
    private ConfigContainerInterface|MockInterface|null $configContainer;
    private ModelFactoryInterface|MockInterface|null $modelFactory;
    private ?UrlToSongMethod $subject;

    /**
     * The same method serves both api versions; the version is only handed to the output
     *
     * @return array<string, array{0: int}>
     */
    public static function apiVersionProvider(): array
    {
        return [
            'api6' => [6],
            'api8' => [8],
        ];
    }

    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleRefusesASongTheCallerCannotSee(int $apiVersion): void
    {
        $song = $this->mock(Song::class);
        $user = $this->mock(User::class);

        $this->configContainer->shouldReceive('get')->with(ConfigurationKeyEnum::SITE_CHARSET)->andReturn('UTF-8');
        $this->modelFactory->shouldReceive('createSong')->with(666)->once()->andReturn($song);
        $song->shouldReceive('isNew')->withNoArgs()->once()->andReturnFalse();
        $song->shouldReceive('isVisible')->with($user)->once()->andReturnFalse();

        $this->expectException(ResultEmptyException::class);
        $this->expectExceptionMessage('666');

        $this->subject->handle(
            $this->mock(GatekeeperInterface::class),
            $this->mock(ResponseInterface::class),
            $this->mock(ApiOutputInterface::class),
            ['url' => 'http://localhost/play/index.php?ssid=abc&type=song&oid=666&uid=1', 'api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            $apiVersion
        );
    }

    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleReturnsASongTheCallerCanSee(int $apiVersion): void
    {
        $song     = $this->mock(Song::class);
        $user     = $this->mock(User::class);
        $response = $this->mock(ResponseInterface::class);
        $output   = $this->mock(ApiOutputInterface::class);
        $stream   = $this->mock(StreamInterface::class);

        $this->configContainer->shouldReceive('get')->with(ConfigurationKeyEnum::SITE_CHARSET)->andReturn('UTF-8');
        $this->modelFactory->shouldReceive('createSong')->with(666)->once()->andReturn($song);
        $song->shouldReceive('isNew')->withNoArgs()->once()->andReturnFalse();
        $song->shouldReceive('isVisible')->with($user)->once()->andReturnTrue();
        $song->shouldReceive('getCatalogId')->withNoArgs()->andReturn(1);
        $user->shouldReceive('getId')->withNoArgs()->andReturn(5);
        $output->shouldReceive('songs')->with($apiVersion, [666], $user, 'some-auth', true, false)->once()->andReturn('songs-result');
        $response->shouldReceive('getBody')->withNoArgs()->once()->andReturn($stream);
        $stream->shouldReceive('write')->with('songs-result')->once();

        $this->assertSame(
            $response,
            $this->subject->handle(
                $this->mock(GatekeeperInterface::class),
                $response,
                $output,
                ['url' => 'http://localhost/play/index.php?ssid=abc&type=song&oid=666&uid=1', 'api_format' => 'json', 'auth' => 'some-auth'],
                $user,
                $apiVersion
            )
        );
    }

    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleReturnsErrorIfUrlCannotBeParsed(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);
        $stream     = $this->mock(StreamInterface::class);

        $result = 'error-result';

        $this->configContainer->shouldReceive('get')
            ->with(ConfigurationKeyEnum::SITE_CHARSET)
            ->once()
            ->andReturn('UTF-8');

        $output->shouldReceive('error')
            ->with(
                $apiVersion,
                ErrorCodeEnum::BAD_REQUEST,
                'Bad Request',
                UrlToSongMethod::ACTION,
                'url'
            )
            ->once()
            ->andReturn($result);

        $response->shouldReceive('getBody')
            ->withNoArgs()
            ->once()
            ->andReturn($stream);
        $stream->shouldReceive('write')
            ->with($result)
            ->once();

        $this->assertSame(
            $response,
            $this->subject->handle(
                $gatekeeper,
                $response,
                $output,
                ['url' => 'not-a-stream-url', 'api_format' => 'json', 'auth' => 'some-auth'],
                $user,
                $apiVersion
            )
        );
    }

    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleThrowsIfUrlIsMissing(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);

        $this->expectException(RequestParamMissingException::class);
        $this->expectExceptionMessage(sprintf(T_('Bad Request: %s'), 'url'));

        $this->subject->handle(
            $gatekeeper,
            $response,
            $output,
            ['api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            $apiVersion
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $this->configContainer = $this->mock(ConfigContainerInterface::class);
        $this->modelFactory    = $this->mock(ModelFactoryInterface::class);

        $this->subject = new UrlToSongMethod(
            $this->configContainer,
            $this->modelFactory
        );
    }
}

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
use Ampache\Module\Api\Method\Exception\AccessDeniedException;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\BookmarkRepositoryInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Mockery\MockInterface;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Resolving the stored bookmark goes through the Bookmark::getBookmarks() database static, so only
 * the guards can be exercised without a database fixture.
 */
class BookmarkDeleteMethodTest extends MockeryTestCase
{
    private BookmarkRepositoryInterface|MockInterface|null $bookmarkRepository;
    private ConfigContainerInterface|MockInterface|null $configContainer;
    private ModelFactoryInterface|MockInterface|null $modelFactory;
    private ?BookmarkDeleteMethod $subject;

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

    /**
     * @return array<string, array{0: int, 1: bool}>
     */
    public static function emptyFilterProvider(): array
    {
        return [
            'api6' => [6, true],
            'api8' => [8, false],
        ];
    }

    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleReturnsErrorIfTypeIsNotSupported(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);
        $stream     = $this->mock(StreamInterface::class);

        $result = 'error-result';

        $output->shouldReceive('error')
            ->with(
                $apiVersion,
                ErrorCodeEnum::BAD_REQUEST,
                'Bad Request: album',
                BookmarkDeleteMethod::ACTION,
                'type'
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
                [
                    'filter' => '666',
                    'type' => 'album',
                    'api_format' => 'json',
                    'auth' => 'some-auth',
                ],
                $user,
                $apiVersion
            )
        );
    }

    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleThrowsIfFilterIsMissing(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);

        $this->expectException(RequestParamMissingException::class);
        $this->expectExceptionMessage(sprintf(T_('Bad Request: %s'), 'filter'));

        $this->subject->handle(
            $gatekeeper,
            $response,
            $output,
            ['api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            $apiVersion
        );
    }

    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleThrowsIfItemIsNotFound(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);
        $song       = $this->mock(Song::class);

        $objectId = 666;

        $this->modelFactory->shouldReceive('createSong')
            ->with($objectId)
            ->once()
            ->andReturn($song);

        $song->shouldReceive('isNew')
            ->withNoArgs()
            ->once()
            ->andReturnTrue();

        $this->expectException(ResultEmptyException::class);
        $this->expectExceptionMessage((string) $objectId);

        $this->subject->handle(
            $gatekeeper,
            $response,
            $output,
            [
                'filter' => (string) $objectId,
                'type' => 'song',
                'api_format' => 'json',
                'auth' => 'some-auth',
            ],
            $user,
            $apiVersion
        );
    }

    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleThrowsIfVideoIsDisabled(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);

        $this->configContainer->shouldReceive('get')
            ->with(ConfigurationKeyEnum::ALLOW_VIDEO)
            ->once()
            ->andReturnFalse();

        $this->expectException(AccessDeniedException::class);
        $this->expectExceptionMessage(T_('Enable: video'));

        $this->subject->handle(
            $gatekeeper,
            $response,
            $output,
            [
                'filter' => '666',
                'type' => 'video',
                'api_format' => 'json',
                'auth' => 'some-auth',
            ],
            $user,
            $apiVersion
        );
    }

    #[DataProvider(methodName: 'emptyFilterProvider')]
    public function testHandleTreatsEmptyFilterAsMissingBelowApi8(int $apiVersion, bool $missing): void
    {
        $this->configContainer->shouldReceive('get')->andReturnTrue();
        $output   = $this->mock(\Ampache\Module\Api\Output\ApiOutputInterface::class);
        $stream   = $this->mock(\Psr\Http\Message\StreamInterface::class);
        $response = $this->mock(\Psr\Http\Message\ResponseInterface::class);

        if ($missing) {
            $this->expectException(\Ampache\Module\Api\Method\Exception\RequestParamMissingException::class);
            $this->expectExceptionMessage('Bad Request: filter');
        } else {
            $output->shouldReceive('error')
                ->with(8, \Ampache\Module\Api\Exception\ErrorCodeEnum::BAD_REQUEST, 'Bad Request: song', 'bookmark_delete', 'type')
                ->once()
                ->andReturn('type-error');
            $response->shouldReceive('getBody')->andReturn($stream);
            $stream->shouldReceive('write')->with('type-error')->once();
        }

        $this->subject->handle(
            $this->mock(\Ampache\Module\Api\Authentication\GatekeeperInterface::class),
            $response,
            $output,
            ['filter' => '', 'type' => 'song', 'api_format' => 'json', 'auth' => 'a'],
            $this->mock(\Ampache\Repository\Model\User::class),
            $apiVersion
        );
        $this->addToAssertionCount(1);
    }

    #[Override]
    protected function setUp(): void
    {
        $this->bookmarkRepository = $this->mock(BookmarkRepositoryInterface::class);
        $this->configContainer    = $this->mock(ConfigContainerInterface::class);
        $this->modelFactory       = $this->mock(ModelFactoryInterface::class);

        $this->subject = new BookmarkDeleteMethod(
            $this->bookmarkRepository,
            $this->configContainer,
            $this->modelFactory
        );
    }
}

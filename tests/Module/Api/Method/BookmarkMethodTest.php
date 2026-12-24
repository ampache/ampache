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

use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\BookmarkRepositoryInterface;
use Ampache\Repository\Model\Bookmark;
use Ampache\Repository\Model\User;
use Mockery\MockInterface;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class BookmarkMethodTest extends MockeryTestCase
{
    private BookmarkRepositoryInterface|MockInterface|null $bookmarkRepository;
    private ?BookmarkMethod $subject;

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
    public function testHandleReturnsEmptyIfNotFound(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);
        $stream     = $this->mock(StreamInterface::class);

        $result = 'empty-result';

        // API8 answers 404 for a bookmark that is not there or not yours, as the other methods do
        $answers = ($apiVersion === 8) ? 0 : 1;
        if ($apiVersion === 8) {
            $this->expectException(ResultEmptyException::class);
        }

        $this->bookmarkRepository->shouldReceive('findById')
            ->with(666)
            ->once()
            ->andReturnNull();

        $output->shouldReceive('writeEmpty')
            ->with($apiVersion, null)
            ->times($answers)
            ->andReturn($result);

        $response->shouldReceive('getBody')
            ->withNoArgs()
            ->times($answers)
            ->andReturn($stream);
        $stream->shouldReceive('write')
            ->with($result)
            ->times($answers);

        $this->assertSame(
            $response,
            $this->subject->handle(
                $gatekeeper,
                $response,
                $output,
                ['filter' => '666', 'api_format' => 'json', 'auth' => 'some-auth'],
                $user,
                $apiVersion
            )
        );
    }

    /**
     * A bookmark belonging to somebody else must not leak
     */
    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleReturnsEmptyIfNotOwnedByUser(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);
        $stream     = $this->mock(StreamInterface::class);
        $bookmark   = $this->mock(Bookmark::class);

        $result = 'empty-result';

        // API8 answers 404 for a bookmark that is not there or not yours, as the other methods do
        $answers = ($apiVersion === 8) ? 0 : 1;
        if ($apiVersion === 8) {
            $this->expectException(ResultEmptyException::class);
        }

        $this->bookmarkRepository->shouldReceive('findById')
            ->with(666)
            ->once()
            ->andReturn($bookmark);

        $bookmark->shouldReceive('ownedByUser')
            ->with($user)
            ->once()
            ->andReturnFalse();

        $output->shouldReceive('writeEmpty')
            ->with($apiVersion, null)
            ->times($answers)
            ->andReturn($result);

        $response->shouldReceive('getBody')
            ->withNoArgs()
            ->times($answers)
            ->andReturn($stream);
        $stream->shouldReceive('write')
            ->with($result)
            ->times($answers);

        $this->assertSame(
            $response,
            $this->subject->handle(
                $gatekeeper,
                $response,
                $output,
                ['filter' => '666', 'api_format' => 'json', 'auth' => 'some-auth'],
                $user,
                $apiVersion
            )
        );
    }

    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleReturnsResult(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);
        $stream     = $this->mock(StreamInterface::class);
        $bookmark   = $this->mock(Bookmark::class);

        $bookmarkId = 42;
        $result     = 'some-result';

        $this->bookmarkRepository->shouldReceive('findById')
            ->with(666)
            ->once()
            ->andReturn($bookmark);

        $bookmark->shouldReceive('ownedByUser')
            ->with($user)
            ->once()
            ->andReturnTrue();
        $bookmark->shouldReceive('getId')
            ->withNoArgs()
            ->once()
            ->andReturn($bookmarkId);

        // the resolved api version must reach the output untouched
        $output->shouldReceive('bookmarks')
            ->with($apiVersion, [$bookmarkId], 'some-auth', true, false)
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
                    'include' => 1,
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

    #[DataProvider(methodName: 'emptyFilterProvider')]
    public function testHandleTreatsEmptyFilterAsMissingBelowApi8(int $apiVersion, bool $missing): void
    {
        if ($missing) {
            $this->expectException(RequestParamMissingException::class);
            $this->expectExceptionMessage('Bad Request: filter');
        } else {
            $this->bookmarkRepository->shouldReceive('findById')->with(0)->once()->andReturnNull();
            $this->expectException(ResultEmptyException::class);
        }

        $this->subject->handle(
            $this->mock(GatekeeperInterface::class),
            $this->mock(ResponseInterface::class),
            $this->mock(ApiOutputInterface::class),
            ['filter' => '', 'api_format' => 'json', 'auth' => 'a'],
            $this->mock(User::class),
            $apiVersion
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $this->bookmarkRepository = $this->mock(BookmarkRepositoryInterface::class);

        $this->subject = new BookmarkMethod(
            $this->bookmarkRepository
        );
    }
}

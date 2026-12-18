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
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\User;
use Mockery\MockInterface;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class ArtistMethodTest extends MockeryTestCase
{
    private ModelFactoryInterface|MockInterface|null $modelFactory;
    private ?ArtistMethod $subject;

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

    /**
     * @return array<string, array{0: string|string[], 1: string[]}>
     */
    public static function includeProvider(): array
    {
        return [
            'comma separated string' => ['songs,albums', ['songs', 'albums']],
            'single value' => ['songs', ['songs']],
            'array input' => [['albums'], ['albums']],
            'the 1 shorthand means everything' => ['1', ['songs', 'albums']],
            'unknown values are dropped' => ['bogus', []],
        ];
    }

    /**
     * A withdrawn artist is refused exactly like an id that was never there, so nothing in the response
     * tells a listener that the artist exists at all.
     */
    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleRefusesAnArtistTheCallerCannotSee(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);
        $artist     = $this->mock(Artist::class);

        $objectId = 666;

        $this->modelFactory->shouldReceive('createArtist')
            ->with($objectId)
            ->once()
            ->andReturn($artist);

        $artist->shouldReceive('isNew')
            ->withNoArgs()
            ->once()
            ->andReturnFalse();
        $artist->shouldReceive('isVisible')
            ->with($user)
            ->once()
            ->andReturnFalse();

        // the tell that the guard fired: the same exception and message an absent id produces
        $this->expectException(ResultEmptyException::class);
        $this->expectExceptionMessage((string) $objectId);

        $this->subject->handle(
            $gatekeeper,
            $response,
            $output,
            ['filter' => (string) $objectId, 'api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            $apiVersion
        );
    }

    #[DataProvider(methodName: 'includeProvider')]
    public function testHandleResolvesInclude(string|array $include, array $expected): void
    {
        $apiVersion = 8;

        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);
        $stream     = $this->mock(StreamInterface::class);
        $artist     = $this->mock(Artist::class);

        $objectId = 666;
        $result   = 'some-result';

        $this->modelFactory->shouldReceive('createArtist')
            ->with($objectId)
            ->once()
            ->andReturn($artist);

        $artist->shouldReceive('isNew')
            ->withNoArgs()
            ->once()
            ->andReturnFalse();
        $artist->shouldReceive('isVisible')
            ->with($user)
            ->once()
            ->andReturnTrue();
        $artist->shouldReceive('getId')
            ->withNoArgs()
            ->once()
            ->andReturn($objectId);
        $user->shouldReceive('getId')
            ->withNoArgs()
            ->once()
            ->andReturn(42);

        $output->shouldReceive('artists')
            ->with($apiVersion, [$objectId], $expected, $user, 'some-auth', false)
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
                    'filter' => (string) $objectId,
                    'include' => $include,
                    'api_format' => 'json',
                    'auth' => 'some-auth',
                ],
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
        $artist     = $this->mock(Artist::class);

        $objectId = 666;
        $result   = 'some-result';

        $this->modelFactory->shouldReceive('createArtist')
            ->with($objectId)
            ->once()
            ->andReturn($artist);

        $artist->shouldReceive('isNew')
            ->withNoArgs()
            ->once()
            ->andReturnFalse();
        $artist->shouldReceive('isVisible')
            ->with($user)
            ->once()
            ->andReturnTrue();
        $artist->shouldReceive('getId')
            ->withNoArgs()
            ->once()
            ->andReturn($objectId);
        $user->shouldReceive('getId')
            ->withNoArgs()
            ->once()
            ->andReturn(42);

        // the resolved api version must reach the output untouched
        $output->shouldReceive('artists')
            ->with($apiVersion, [$objectId], [], $user, 'some-auth', false)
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
                ['filter' => (string) $objectId, 'api_format' => 'json', 'auth' => 'some-auth'],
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
    public function testHandleThrowsIfNotFound(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);
        $artist     = $this->mock(Artist::class);

        $objectId = 666;

        $this->modelFactory->shouldReceive('createArtist')
            ->with($objectId)
            ->once()
            ->andReturn($artist);

        $artist->shouldReceive('isNew')
            ->withNoArgs()
            ->once()
            ->andReturnTrue();

        $this->expectException(ResultEmptyException::class);
        $this->expectExceptionMessage((string) $objectId);

        $this->subject->handle(
            $gatekeeper,
            $response,
            $output,
            ['filter' => (string) $objectId, 'api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            $apiVersion
        );
    }

    #[DataProvider(methodName: 'emptyFilterProvider')]
    public function testHandleTreatsEmptyFilterAsMissingBelowApi8(int $apiVersion, bool $missing): void
    {
        if ($missing) {
            $this->expectException(\Ampache\Module\Api\Method\Exception\RequestParamMissingException::class);
            $this->expectExceptionMessage('Bad Request: filter');
        } else {
            $item = $this->mock(\Ampache\Repository\Model\Artist::class);
            $item->shouldReceive('isNew')->andReturnTrue();
            $this->modelFactory->shouldReceive('createArtist')->with(0)->once()->andReturn($item);
            $this->expectException(\Ampache\Module\Api\Method\Exception\ResultEmptyException::class);
        }

        $this->subject->handle(
            $this->mock(\Ampache\Module\Api\Authentication\GatekeeperInterface::class),
            $this->mock(\Psr\Http\Message\ResponseInterface::class),
            $this->mock(\Ampache\Module\Api\Output\ApiOutputInterface::class),
            ['filter' => '', 'api_format' => 'json', 'auth' => 'a'],
            $this->mock(\Ampache\Repository\Model\User::class),
            $apiVersion
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $this->modelFactory = $this->mock(ModelFactoryInterface::class);

        $this->subject = new ArtistMethod(
            $this->modelFactory
        );
    }
}

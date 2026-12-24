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
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Method\Exception\AccessFailedException;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Repository\Model\User;
use Mockery\MockInterface;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Creating the catalog goes through the Catalog::create() database static, so only the guards ahead
 * of it can be exercised without a database fixture.
 */
class CatalogAddMethodTest extends MockeryTestCase
{
    private MockInterface|PrivilegeCheckerInterface|null $privilegeChecker;
    private ?CatalogAddMethod $subject;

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
    public static function emptyNameProvider(): array
    {
        return [
            'api6' => [6, true],
            'api8' => [8, false],
        ];
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: string}>
     */
    public static function missingParameterProvider(): array
    {
        return [
            'no name' => [['path' => '/some/path'], 'name'],
            'no path' => [['name' => 'some-name'], 'path'],
        ];
    }

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function remoteTypeProvider(): array
    {
        return [
            'api6 remote' => [6, 'remote'],
            'api8 remote' => [8, 'remote'],
        ];
    }

    // a beets web server takes no login, so the request goes on to the path check
    public function testHandleAsksNoLoginForABeetsremoteCatalog(): void
    {
        $user     = $this->mock(User::class);
        $output   = $this->mock(ApiOutputInterface::class);
        $response = $this->mock(ResponseInterface::class);
        $stream   = $this->mock(StreamInterface::class);

        $this->mockAccess($user, true);

        $output->shouldReceive('error')
            ->with(8, ErrorCodeEnum::BAD_REQUEST, 'Bad Request: not-a-url', CatalogAddMethod::ACTION, 'path')
            ->once()
            ->andReturn('path-error');
        $response->shouldReceive('getBody')->withNoArgs()->once()->andReturn($stream);
        $stream->shouldReceive('write')->with('path-error')->once();

        $this->subject->handle(
            $this->mock(GatekeeperInterface::class),
            $response,
            $output,
            ['name' => 'some-name', 'path' => 'not-a-url', 'type' => 'beetsremote', 'api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            8
        );
    }

    #[DataProvider(methodName: 'remoteTypeProvider')]
    public function testHandleReturnsErrorIfRemoteCatalogHasNoUsername(int $apiVersion, string $type): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);
        $stream     = $this->mock(StreamInterface::class);

        $result = 'error-result';

        $this->mockAccess($user, true);

        $output->shouldReceive('error')
            ->with(
                $apiVersion,
                ErrorCodeEnum::BAD_REQUEST,
                'Bad Request',
                CatalogAddMethod::ACTION,
                'username'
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
                    'name' => 'some-name',
                    'path' => 'https://some.host/stream',
                    'type' => $type,
                    'api_format' => 'json',
                    'auth' => 'some-auth',
                ],
                $user,
                $apiVersion
            )
        );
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

        $this->mockAccess($user, true);

        $output->shouldReceive('error')
            ->with(
                $apiVersion,
                ErrorCodeEnum::BAD_REQUEST,
                'Bad Request: bogus',
                CatalogAddMethod::ACTION,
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
                    'name' => 'some-name',
                    'path' => '/some/path',
                    'type' => 'bogus',
                    'api_format' => 'json',
                    'auth' => 'some-auth',
                ],
                $user,
                $apiVersion
            )
        );
    }

    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleThrowsIfAccessDenied(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);

        $this->mockAccess($user, false);

        $this->expectException(AccessFailedException::class);
        $this->expectExceptionMessage(sprintf(T_('Require: %s'), 75));

        $this->subject->handle(
            $gatekeeper,
            $response,
            $output,
            ['api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            $apiVersion
        );
    }

    /**
     * @param array<string, string> $input
     */
    #[DataProvider(methodName: 'missingParameterProvider')]
    public function testHandleThrowsIfParameterIsMissing(array $input, string $missing): void
    {
        $apiVersion = 8;

        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);

        $this->mockAccess($user, true);

        $this->expectException(RequestParamMissingException::class);
        $this->expectExceptionMessage(sprintf(T_('Bad Request: %s'), $missing));

        $this->subject->handle(
            $gatekeeper,
            $response,
            $output,
            [...$input, 'api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            $apiVersion
        );
    }

    #[DataProvider(methodName: 'emptyNameProvider')]
    public function testHandleTreatsEmptyNameAsMissingBelowApi8(int $apiVersion, bool $missing): void
    {
        $user     = $this->mock(User::class);
        $output   = $this->mock(ApiOutputInterface::class);
        $response = $this->mock(ResponseInterface::class);
        $stream   = $this->mock(StreamInterface::class);

        $user->shouldReceive('getId')->andReturn(1);
        $this->privilegeChecker->shouldReceive('check')->andReturnTrue();

        if ($missing) {
            $this->expectException(RequestParamMissingException::class);
            $this->expectExceptionMessage('Bad Request: name');
        } else {
            $output->shouldReceive('error')
                ->with(8, ErrorCodeEnum::BAD_REQUEST, 'Bad Request: bogus', 'catalog_add', 'type')
                ->once()
                ->andReturn('type-error');
            $response->shouldReceive('getBody')->andReturn($stream);
            $stream->shouldReceive('write')->with('type-error')->once();
        }

        $this->subject->handle(
            $this->mock(GatekeeperInterface::class),
            $response,
            $output,
            ['name' => '', 'path' => '/some/path', 'type' => 'bogus', 'api_format' => 'json', 'auth' => 'a'],
            $user,
            $apiVersion
        );
        $this->addToAssertionCount(1);
    }

    #[Override]
    protected function setUp(): void
    {
        $this->privilegeChecker = $this->mock(PrivilegeCheckerInterface::class);

        $this->subject = new CatalogAddMethod(
            $this->privilegeChecker
        );
    }

    private function mockAccess(MockInterface $user, bool $granted): void
    {
        $user->shouldReceive('getId')
            ->withNoArgs()
            ->once()
            ->andReturn(42);

        $this->privilegeChecker->shouldReceive('check')
            ->with(AccessTypeEnum::INTERFACE, AccessLevelEnum::MANAGER, 42)
            ->once()
            ->andReturn($granted);
    }
}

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
use Ampache\Repository\Model\User;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Creating the playlist goes through the Playlist::create() database static, so only the missing
 * parameter guard can be exercised without a database fixture.
 */
class PlaylistCreateMethodTest extends MockeryTestCase
{
    private ?PlaylistCreateMethod $subject;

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
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function refusedInputProvider(): array
    {
        return [
            'unknown type' => ['Mix', 'bogus', 'Bad Request: bogus', 'type'],
            'empty name' => ['', 'private', 'Bad Request: name', 'name'],
            'blank name' => ['   ', 'public', 'Bad Request: name', 'name'],
        ];
    }

    public function testHandleRefusesAGuest(): void
    {
        $this->expectException(AccessFailedException::class);

        $this->subject->handle(
            $this->mock(GatekeeperInterface::class),
            $this->mock(ResponseInterface::class),
            $this->mock(ApiOutputInterface::class),
            ['name' => 'Mix', 'api_format' => 'json', 'auth' => 'some-auth'],
            $this->userWithAccess(5),
            8
        );
    }

    #[DataProvider(methodName: 'refusedInputProvider')]
    public function testHandleRefusesAnUnknownTypeAndAnEmptyName(string $name, string $type, string $message, string $field): void
    {
        $output = $this->mock(ApiOutputInterface::class);
        $output->shouldReceive('error')
            ->with(8, ErrorCodeEnum::BAD_REQUEST, $message, 'playlist_create', $field)
            ->once()
            ->andReturn('refused');

        $body = $this->mock(StreamInterface::class);
        $body->shouldReceive('write')->with('refused')->once();
        $response = $this->mock(ResponseInterface::class);
        $response->shouldReceive('getBody')->andReturn($body);

        $this->assertSame(
            $response,
            $this->subject->handle(
                $this->mock(GatekeeperInterface::class),
                $response,
                $output,
                ['name' => $name, 'type' => $type, 'api_format' => 'json', 'auth' => 'some-auth'],
                $this->userWithAccess(25),
                8
            )
        );
    }

    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleThrowsIfNameIsMissing(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->userWithAccess(25);

        $this->expectException(RequestParamMissingException::class);
        $this->expectExceptionMessage(sprintf(T_('Bad Request: %s'), 'name'));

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
        $this->subject = new PlaylistCreateMethod();
    }

    private function userWithAccess(int $access): User
    {
        $user         = $this->mock(User::class);
        $user->access = $access;

        return $user;
    }
}

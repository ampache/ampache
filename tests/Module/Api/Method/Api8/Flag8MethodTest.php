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

namespace Ampache\Module\Api\Method\Api8;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class Flag8MethodTest extends MockeryTestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function notABooleanProvider(): array
    {
        return [
            'word' => ['bogus'],
            'number' => ['7'],
        ];
    }

    #[DataProvider(methodName: 'notABooleanProvider')]
    public function testHandleRefusesAFlagThatIsNotABoolean(string $flag): void
    {
        $config = $this->mock(ConfigContainerInterface::class);
        $config->shouldReceive('get')->with(ConfigurationKeyEnum::RATINGS)->andReturnTrue();

        $output = $this->mock(ApiOutputInterface::class);
        $output->shouldReceive('error')
            ->with(8, ErrorCodeEnum::BAD_REQUEST, 'Bad Request: ' . $flag, 'flag', 'flag')
            ->once()
            ->andReturn('refused');

        $body = $this->mock(StreamInterface::class);
        $body->shouldReceive('write')->with('refused')->once();
        $response = $this->mock(ResponseInterface::class);
        $response->shouldReceive('getBody')->andReturn($body);

        $user = $this->mock(User::class);
        $user->shouldReceive('getId')->andReturn(1);

        $this->assertSame(
            $response,
            (new Flag8Method($config))->handle(
                $this->mock(GatekeeperInterface::class),
                $response,
                $output,
                ['filter' => '1', 'type' => 'song', 'flag' => $flag, 'api_format' => 'json', 'auth' => 'some-auth'],
                $user,
                8
            )
        );
    }
}

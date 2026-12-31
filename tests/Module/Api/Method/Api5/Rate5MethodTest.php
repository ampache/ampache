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

namespace Ampache\Module\Api\Method\Api5;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;

class Rate5MethodTest extends MockeryTestCase
{
    // `stream` is a rating type with no class behind it, so it answers like any other bad type
    public function testHandleRefusesATypeWithoutAClass(): void
    {
        $config        = $this->mock(ConfigContainerInterface::class);
        $streamFactory = $this->mock(StreamFactoryInterface::class);
        $response      = $this->mock(ResponseInterface::class);
        $output        = $this->mock(ApiOutputInterface::class);
        $stream        = $this->mock(StreamInterface::class);

        $config->shouldReceive('get')->with(ConfigurationKeyEnum::RATINGS)->andReturnTrue();
        $output->expects('error')
            ->with(5, ErrorCodeEnum::BAD_REQUEST, 'Bad Request: stream', Rate5Method::ACTION, 'type')
            ->andReturn('error-result');
        $streamFactory->expects('createStream')->with('error-result')->andReturn($stream);
        $response->expects('withBody')->with($stream)->andReturnSelf();

        $result = new Rate5Method($config, $streamFactory)->handle(
            $this->mock(GatekeeperInterface::class),
            $response,
            $output,
            ['type' => 'stream', 'id' => '1', 'rating' => 3, 'api_format' => 'json', 'auth' => 'some-auth'],
            $this->mock(User::class),
            5
        );

        $this->assertSame($response, $result);
    }

    public function testHandleTreatsAnEmptyIdAsMissing(): void
    {
        $config = $this->mock(ConfigContainerInterface::class);
        $config->shouldReceive('get')->with(ConfigurationKeyEnum::RATINGS)->andReturnTrue();

        $subject = new Rate5Method($config, $this->mock(StreamFactoryInterface::class));

        $this->expectException(RequestParamMissingException::class);
        $this->expectExceptionMessage('Bad Request: id');

        $subject->handle(
            $this->mock(GatekeeperInterface::class),
            $this->mock(ResponseInterface::class),
            $this->mock(ApiOutputInterface::class),
            ['type' => 'song', 'id' => '', 'rating' => '5', 'api_format' => 'json', 'auth' => 'some-auth'],
            $this->mock(User::class),
            5
        );
    }
}

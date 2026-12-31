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
use Ampache\Module\Api\Method\Api6\LastShouts6Method;
use Ampache\Module\Api\Method\Api8\LastShouts8Method;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\ShoutRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class AbstractLastShoutsMethodTest extends MockeryTestCase
{
    public function testHandleListsEveryShoutWithoutAUserInApi8(): void
    {
        $configContainer = $this->mock(ConfigContainerInterface::class);
        $shoutRepository = $this->mock(ShoutRepositoryInterface::class);
        $response        = $this->mock(ResponseInterface::class);
        $output          = $this->mock(ApiOutputInterface::class);
        $stream          = $this->mock(StreamInterface::class);

        $configContainer->shouldReceive('get')->with(ConfigurationKeyEnum::SOCIABLE)->once()->andReturnTrue();
        $configContainer->shouldReceive('getInt')->with(ConfigurationKeyEnum::POPULAR_THRESHOLD)->once()->andReturn(10);
        $shoutRepository->shouldReceive('getTop')->with(10, null)->once()->andReturn(new \ArrayIterator([]));
        $output->shouldReceive('shouts')->with(8, [])->once()->andReturn('shouts-result');
        $response->shouldReceive('getBody')->withNoArgs()->once()->andReturn($stream);
        $stream->shouldReceive('write')->with('shouts-result')->once();

        $subject = new LastShouts8Method($configContainer, $shoutRepository);

        $this->assertSame(
            $response,
            $subject->handle(
                $this->mock(GatekeeperInterface::class),
                $response,
                $output,
                ['api_format' => 'json', 'auth' => 'some-auth'],
                $this->mock(User::class),
                8
            )
        );
    }

    public function testHandleRequiresTheUserInApi6(): void
    {
        $configContainer = $this->mock(ConfigContainerInterface::class);
        $configContainer->shouldReceive('get')->with(ConfigurationKeyEnum::SOCIABLE)->once()->andReturnTrue();

        $subject = new LastShouts6Method($configContainer, $this->mock(ShoutRepositoryInterface::class));

        $this->expectException(RequestParamMissingException::class);
        $this->expectExceptionMessage('Bad Request: username');

        $subject->handle(
            $this->mock(GatekeeperInterface::class),
            $this->mock(ResponseInterface::class),
            $this->mock(ApiOutputInterface::class),
            ['api_format' => 'json', 'auth' => 'some-auth'],
            $this->mock(User::class),
            6
        );
    }
}

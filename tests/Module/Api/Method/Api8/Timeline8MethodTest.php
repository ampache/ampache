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
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\User\Activity\UserActivityAccessCheckerInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserActivityRepositoryInterface;
use Ampache\Repository\UserRepositoryInterface;
use Override;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class Timeline8MethodTest extends MockeryTestCase
{
    private mixed $previousDic = null;

    public function testAnUnknownUserGetsAnEmptyTimelineNotAnEmptyBody(): void
    {
        $users = $this->mock(UserRepositoryInterface::class);
        $users->shouldReceive('findByUsername')->with('nobody')->andReturnNull();
        $dic = $this->mock(ContainerInterface::class);
        $dic->shouldReceive('get')->with(UserRepositoryInterface::class)->andReturn($users);
        $this->previousDic = $GLOBALS['dic'] ?? null;
        $GLOBALS['dic']    = $dic;

        $config = $this->mock(ConfigContainerInterface::class);
        $config->shouldReceive('get')->with(ConfigurationKeyEnum::SOCIABLE)->andReturnTrue();

        $output = $this->mock(ApiOutputInterface::class);
        $output->shouldReceive('timeline')->with(8, [])->once()->andReturn('{"activity":[]}');

        $body = $this->mock(StreamInterface::class);
        $body->shouldReceive('write')->with('{"activity":[]}')->once();
        $response = $this->mock(ResponseInterface::class);
        $response->shouldReceive('getBody')->andReturn($body);

        $subject = new Timeline8Method(
            $config,
            $this->mock(UserActivityRepositoryInterface::class),
            $this->mock(UserActivityAccessCheckerInterface::class),
        );

        $this->assertSame(
            $response,
            $subject->handle(
                $this->mock(GatekeeperInterface::class),
                $response,
                $output,
                ['username' => 'nobody', 'api_format' => 'json', 'auth' => 'some-auth'],
                $this->mock(User::class),
                8
            )
        );
    }

    #[Override]
    protected function tearDown(): void
    {
        $GLOBALS['dic'] = $this->previousDic;

        parent::tearDown();
    }
}

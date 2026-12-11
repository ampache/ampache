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

namespace Ampache\Module\Application\LocalPlay;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryTestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class AddInstanceActionTest extends MockeryTestCase
{
    // the controller is a preference left unset until one is picked, and a null config value threw a TypeError
    public function testAnUnsetControllerAddsNothingAndGoesBackToTheInstances(): void
    {
        $configContainer = Mockery::mock(ConfigContainerInterface::class);
        $configContainer->shouldReceive('isFeatureEnabled')->with(ConfigurationKeyEnum::ALLOW_LOCALPLAY_PLAYBACK)->andReturnTrue();
        $configContainer->shouldReceive('get')->with(ConfigurationKeyEnum::LOCALPLAY_CONTROLLER)->andReturnNull();
        $configContainer->shouldReceive('getWebPath')->andReturn('/ampache');

        $gatekeeper = Mockery::mock(GuiGatekeeperInterface::class);
        $gatekeeper->shouldReceive('mayAccess')->andReturnTrue();

        $response = Mockery::mock(ResponseInterface::class);
        $response->shouldReceive('withHeader')->with('Location', '/ampache/localplay.php?action=show_instances')->once()->andReturnSelf();
        $responseFactory = Mockery::mock(ResponseFactoryInterface::class);
        $responseFactory->shouldReceive('createResponse')->with(302)->andReturn($response);

        $subject = new AddInstanceAction($configContainer, $responseFactory);

        self::assertSame($response, $subject->run(Mockery::mock(ServerRequestInterface::class), $gatekeeper));
    }
}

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

use Ampache\Gui\Preferences\PreferenceChoiceProviderInterface;
use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;

class PreferenceEdit5MethodTest extends MockeryTestCase
{
    // API5 wrote any value, so a list preference could hold one the preferences page never offers
    public function testAValueOutsideTheListIsRefusedAsTheValue(): void
    {
        $user = $this->mock(User::class);
        $user->shouldReceive('getId')->andReturn(42);
        $users = $this->mock(UserRepositoryInterface::class);
        $users->shouldReceive('getPreferenceRows')->with(42, null, true)->once()->andReturn([]);
        $choiceProvider = $this->mock(PreferenceChoiceProviderInterface::class);
        $choiceProvider->shouldReceive('find')->once()->andReturn(['dark' => 'Dark', 'light' => 'Light']);
        $output = $this->mock(ApiOutputInterface::class);
        $output->shouldReceive('error')
            ->with(5, ErrorCodeEnum::BAD_REQUEST, 'Bad Request: pink', 'preference_edit', 'value')
            ->once()
            ->andReturn('error');
        $stream        = $this->mock(StreamInterface::class);
        $streamFactory = $this->mock(StreamFactoryInterface::class);
        $streamFactory->shouldReceive('createStream')->with('error')->once()->andReturn($stream);
        $response = $this->mock(ResponseInterface::class);
        $response->shouldReceive('withBody')->with($stream)->once()->andReturnSelf();

        $subject = new PreferenceEdit5Method(
            $this->mock(PrivilegeCheckerInterface::class),
            $streamFactory,
            $choiceProvider,
            $users
        );

        $this->assertSame(
            $response,
            $subject->handle(
                $this->mock(GatekeeperInterface::class),
                $response,
                $output,
                ['filter' => 'theme_color', 'value' => 'pink', 'api_format' => 'json', 'auth' => 'some-auth'],
                $user,
                5
            )
        );
    }
}

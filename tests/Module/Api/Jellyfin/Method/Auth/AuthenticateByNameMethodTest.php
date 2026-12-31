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

namespace Ampache\Module\Api\Jellyfin\Method\Auth;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Api\Jellyfin\JellyfinServerId;
use Ampache\Module\Api\Jellyfin\JellyfinSessionMinter;
use Ampache\Module\Authentication\AuthenticationManagerInterface;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\NetworkCheckerInterface;
use Ampache\Module\Database\DatabaseConnectionInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\UpdateInfoRepositoryInterface;
use Ampache\Repository\UserRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;

class AuthenticateByNameMethodTest extends TestCase
{
    public function testAGoodPasswordFromOutsideTheApiAccessListIsRefused(): void
    {
        $user           = $this->createMock(User::class);
        $user->disabled = false;
        $user->method('getId')->willReturn(42);

        $authenticationManager = $this->createMock(AuthenticationManagerInterface::class);
        $authenticationManager->method('login')->willReturn(['success' => true]);
        $userRepository = $this->createMock(UserRepositoryInterface::class);
        $userRepository->method('findByUsername')->willReturn($user);
        $configContainer = $this->createMock(ConfigContainerInterface::class);
        $configContainer->method('isFeatureEnabled')->willReturn(true);

        $networkChecker = $this->createMock(NetworkCheckerInterface::class);
        $networkChecker->expects(static::once())
            ->method('check')
            ->with(AccessTypeEnum::API, 42, AccessLevelEnum::GUEST)
            ->willReturn(false);

        $body = $this->createMock(StreamInterface::class);
        $body->method('__toString')->willReturn('{"Username":"someone","Pw":"secret"}');
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getBody')->willReturn($body);

        $subject = new AuthenticateByNameMethod(
            $configContainer,
            $networkChecker,
            $authenticationManager,
            new JellyfinSessionMinter(
                $this->createMock(DatabaseConnectionInterface::class),
                new JellyfinServerId($this->createMock(UpdateInfoRepositoryInterface::class))
            ),
            $userRepository,
        );

        self::assertSame(401, $subject->handle($request, null)->status);
    }
}

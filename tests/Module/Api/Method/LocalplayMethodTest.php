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
use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\Exception\AccessFailedException;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Repository\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;

/**
 * Reaching the controller needs the localplay database statics, so only the guards ahead of it are exercised.
 */
class LocalplayMethodTest extends MockeryTestCase
{
    /**
     * @return array<string, array{0: int}>
     */
    public static function olderVersionProvider(): array
    {
        return [
            'api5' => [5],
            'api6' => [6],
        ];
    }

    public function testHandleChecksAccessBeforeTheCommandInApi8(): void
    {
        $configContainer  = $this->mock(ConfigContainerInterface::class);
        $privilegeChecker = $this->mock(PrivilegeCheckerInterface::class);
        $user             = $this->mock(User::class);

        $configContainer->shouldReceive('get')->with('localplay_level')->once()->andReturn(100);
        $user->shouldReceive('getId')->withNoArgs()->andReturn(1);
        $privilegeChecker->shouldReceive('check')
            ->with(AccessTypeEnum::LOCALPLAY, \Mockery::any(), 1)
            ->once()
            ->andReturnFalse();

        $this->expectException(AccessFailedException::class);

        $this->subject(8, $configContainer, $privilegeChecker)->handle(
            $this->mock(GatekeeperInterface::class),
            $this->mock(ResponseInterface::class),
            $this->mock(ApiOutputInterface::class),
            ['api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            8
        );
    }

    #[DataProvider(methodName: 'olderVersionProvider')]
    public function testHandleValidatesTheCommandBeforeAccessBelowApi8(int $apiVersion): void
    {
        $configContainer  = $this->mock(ConfigContainerInterface::class);
        $privilegeChecker = $this->mock(PrivilegeCheckerInterface::class);
        $privilegeChecker->shouldNotReceive('check');

        $this->expectException(RequestParamMissingException::class);
        $this->expectExceptionMessage('Bad Request: command');

        $this->subject($apiVersion, $configContainer, $privilegeChecker)->handle(
            $this->mock(GatekeeperInterface::class),
            $this->mock(ResponseInterface::class),
            $this->mock(ApiOutputInterface::class),
            ['api_format' => 'json', 'auth' => 'some-auth'],
            $this->mock(User::class),
            $apiVersion
        );
    }

    private function subject(
        int $apiVersion,
        ConfigContainerInterface $configContainer,
        PrivilegeCheckerInterface $privilegeChecker,
    ): MethodInterface {
        return ($apiVersion === 5)
            ? new Api5\Localplay5Method($configContainer, $privilegeChecker, $this->mock(\Psr\Http\Message\StreamFactoryInterface::class))
            : new LocalplayMethod($configContainer, $privilegeChecker);
    }
}

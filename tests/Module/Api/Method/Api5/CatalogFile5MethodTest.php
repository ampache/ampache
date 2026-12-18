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
use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

class CatalogFile5MethodTest extends MockeryTestCase
{
    public function testHandleTreatsEmptyValueAsMissing(): void
    {
        $checker = $this->mock(PrivilegeCheckerInterface::class);
        $checker->shouldReceive('check')->andReturnTrue();
        $user     = $this->mock(User::class);
        $user->id = 1;

        $this->expectException(RequestParamMissingException::class);
        $this->expectExceptionMessage('Bad Request: file');

        (new CatalogFile5Method($this->mock(ConfigContainerInterface::class), $checker, $this->mock(StreamFactoryInterface::class)))->handle(
            $this->mock(GatekeeperInterface::class),
            $this->mock(ResponseInterface::class),
            $this->mock(ApiOutputInterface::class),
            ['catalog' => '1', 'file' => '', 'task' => 'add'] + ['api_format' => 'json', 'auth' => 'a'],
            $user,
            5
        );
    }
}

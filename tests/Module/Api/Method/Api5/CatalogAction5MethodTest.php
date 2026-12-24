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

use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;

class CatalogAction5MethodTest extends MockeryTestCase
{
    public function testHandleRejectsScanCatalogFolders(): void
    {
        $checker       = $this->mock(PrivilegeCheckerInterface::class);
        $streamFactory = $this->mock(StreamFactoryInterface::class);
        $response      = $this->mock(ResponseInterface::class);
        $output        = $this->mock(ApiOutputInterface::class);
        $stream        = $this->mock(StreamInterface::class);
        $user          = $this->mock(User::class);
        $user->id      = 1;

        $checker->shouldReceive('check')->andReturnTrue();
        $output->shouldReceive('error')
            ->with(5, ErrorCodeEnum::BAD_REQUEST, 'Bad Request: scan_catalog_folders', 'catalog_action', 'task')
            ->once()
            ->andReturn('error-result');
        $streamFactory->shouldReceive('createStream')->with('error-result')->once()->andReturn($stream);
        $response->shouldReceive('withBody')->with($stream)->once()->andReturn($response);

        $this->assertSame(
            $response,
            (new CatalogAction5Method($checker, $streamFactory))->handle(
                $this->mock(GatekeeperInterface::class),
                $response,
                $output,
                ['catalog' => '1', 'task' => 'scan_catalog_folders', 'api_format' => 'json', 'auth' => 'a'],
                $user,
                5
            )
        );
    }

    public function testHandleTreatsEmptyValueAsMissing(): void
    {
        $checker = $this->mock(PrivilegeCheckerInterface::class);
        $checker->shouldReceive('check')->andReturnTrue();
        $user     = $this->mock(User::class);
        $user->id = 1;

        $this->expectException(RequestParamMissingException::class);
        $this->expectExceptionMessage('Bad Request: catalog');

        (new CatalogAction5Method($checker, $this->mock(StreamFactoryInterface::class)))->handle(
            $this->mock(GatekeeperInterface::class),
            $this->mock(ResponseInterface::class),
            $this->mock(ApiOutputInterface::class),
            ['catalog' => '', 'task' => 'clean_catalog'] + ['api_format' => 'json', 'auth' => 'a'],
            $user,
            5
        );
    }
}

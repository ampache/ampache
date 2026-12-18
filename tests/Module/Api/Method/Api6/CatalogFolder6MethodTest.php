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

namespace Ampache\Module\Api\Method\Api6;

use Ampache\Config\ConfigContainerInterface;
use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Method\Api8\CatalogFolder8Method;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Repository\CatalogFilterRepositoryInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserRepositoryInterface;
use Mockery\MockInterface;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class CatalogFolder6MethodTest extends MockeryTestCase
{
    private MockInterface|ConfigContainerInterface $configContainer;
    private MockInterface|PrivilegeCheckerInterface $privilegeChecker;

    public function testHandleKeepsEmptyFolderOnApi8(): void
    {
        $output   = $this->mock(ApiOutputInterface::class);
        $response = $this->mock(ResponseInterface::class);
        $this->expectErrorWritten($output, $response, 8, 'Bad Request: bogus', 'task', 'catalog_folder');

        $this->invoke(new CatalogFolder8Method($this->configContainer, $this->privilegeChecker, $this->mock(CatalogFilterRepositoryInterface::class), $this->mock(UserRepositoryInterface::class)), ['filter' => '1', 'folder' => '', 'task' => 'bogus'], 8, $output, $response);
    }

    public function testHandleTreatsEmptyFolderAsMissingBelowApi8(): void
    {
        $this->expectException(RequestParamMissingException::class);
        $this->expectExceptionMessage('Bad Request: folder');

        $this->invoke(new CatalogFolder6Method($this->configContainer, $this->privilegeChecker, $this->mock(CatalogFilterRepositoryInterface::class), $this->mock(UserRepositoryInterface::class)), ['filter' => '1', 'folder' => '', 'task' => 'bogus'], 6);
    }

    #[Override]
    protected function setUp(): void
    {
        $this->configContainer  = $this->mock(ConfigContainerInterface::class);
        $this->privilegeChecker = $this->mock(PrivilegeCheckerInterface::class);
        $this->privilegeChecker->shouldReceive('check')->andReturnTrue();
    }

    private function expectErrorWritten(ApiOutputInterface $output, ResponseInterface $response, int $apiVersion, string $message, string $type, string $action): void
    {
        $stream = $this->mock(StreamInterface::class);

        $output->shouldReceive('error')
            ->with($apiVersion, ErrorCodeEnum::BAD_REQUEST, $message, $action, $type)
            ->once()
            ->andReturn('error-result');
        $response->shouldReceive('getBody')->andReturn($stream);
        $stream->shouldReceive('write')->with('error-result')->once();
    }

    /**
     * @param array<string, mixed> $input
     */
    private function invoke(object $subject, array $input, int $apiVersion, ?ApiOutputInterface $output = null, ?ResponseInterface $response = null): void
    {
        $user     = $this->mock(User::class);
        $user->id = 1;
        $user->shouldReceive('getId')->andReturn(1);

        $subject->handle(
            $this->mock(GatekeeperInterface::class),
            $response ?? $this->mock(ResponseInterface::class),
            $output ?? $this->mock(ApiOutputInterface::class),
            $input + ['api_format' => 'json', 'auth' => 'a'],
            $user,
            $apiVersion
        );
    }
}

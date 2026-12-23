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
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\Api\Jellyfin\QuickConnect\QuickConnectResultMapper;
use Ampache\Module\QuickConnect\QuickConnectService;
use Ampache\Repository\QuickConnectRepositoryInterface;
use Ampache\Repository\UserRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

class QuickConnectInitiateMethodTest extends TestCase
{
    private QuickConnectRepositoryInterface&MockObject $repository;

    public function testWithADeviceIdStartsThePairing(): void
    {
        $this->repository->expects(self::once())->method('create');

        $response = $this->subject()->handle($this->request('MediaBrowser Client="Finamp", Device="Phone", DeviceId="abc", Version="1.0"'), null);

        self::assertSame(200, $response->status);
    }

    // without Authorization this used to answer "Too many requests", which clients show as QuickConnect off
    public function testWithoutADeviceIdAnswersBadRequest(): void
    {
        $this->repository->expects(self::never())->method('create');

        $response = $this->subject()->handle($this->request(''), null);

        self::assertSame(400, $response->status);
        self::assertArrayHasKey('Message', $response->headers);
    }

    protected function setUp(): void
    {
        $this->repository = $this->createMock(QuickConnectRepositoryInterface::class);
    }

    private function request(string $authorization): ServerRequestInterface
    {
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getHeaderLine')->willReturnMap([
            ['Authorization', $authorization],
            ['X-Emby-Authorization', ''],
        ]);

        return $request;
    }

    private function subject(): QuickConnectInitiateMethod
    {
        $configContainer = $this->createStub(ConfigContainerInterface::class);
        $configContainer->method('getBool')->willReturnCallback(
            static fn(string $key): bool => $key === ConfigurationKeyEnum::QUICKCONNECT_ENABLE
        );

        return new QuickConnectInitiateMethod(
            new QuickConnectResultMapper(),
            new QuickConnectService($configContainer, $this->repository, $this->createStub(UserRepositoryInterface::class)),
        );
    }
}

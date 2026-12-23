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
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Method\Api6\Rate6Method;
use Ampache\Module\Api\Method\Api8\Rate8Method;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class AbstractRateMethodTest extends MockeryTestCase
{
    /**
     * @return array<string, array{0: class-string<AbstractRateMethod>, 1: int, 2: string}>
     */
    public static function versionProvider(): array
    {
        return [
            'api6 names it id' => [Rate6Method::class, 6, 'id'],
            'api8 names it filter' => [Rate8Method::class, 8, 'filter'],
        ];
    }

    /**
     * `stream` is a rating type with no class behind it, so it answers like any other bad type
     *
     * @param class-string<AbstractRateMethod> $className
     */
    #[DataProvider(methodName: 'versionProvider')]
    public function testHandleRefusesATypeWithoutAClass(
        string $className,
        int $apiVersion,
        string $filterKey,
    ): void {
        $configContainer = $this->mock(ConfigContainerInterface::class);
        $response        = $this->mock(ResponseInterface::class);
        $output          = $this->mock(ApiOutputInterface::class);
        $stream          = $this->mock(StreamInterface::class);

        $configContainer->shouldReceive('get')->with(ConfigurationKeyEnum::RATINGS)->once()->andReturnTrue();

        $output->shouldReceive('error')
            ->with($apiVersion, ErrorCodeEnum::BAD_REQUEST, 'Bad Request: stream', AbstractRateMethod::ACTION, 'type')
            ->once()
            ->andReturn('error-result');
        $response->shouldReceive('getBody')->withNoArgs()->once()->andReturn($stream);
        $stream->shouldReceive('write')->with('error-result')->once();

        new $className($configContainer)->handle(
            $this->mock(GatekeeperInterface::class),
            $response,
            $output,
            [$filterKey => '1', 'type' => 'stream', 'rating' => 3, 'api_format' => 'json', 'auth' => 'some-auth'],
            $this->mock(User::class),
            $apiVersion
        );
    }
}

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
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class SearchRulesMethodTest extends MockeryTestCase
{
    /**
     * @return array<string, array{0: int}>
     */
    public static function oldApiVersionProvider(): array
    {
        return [
            'api5' => [5],
            'api6' => [6],
        ];
    }

    #[DataProvider(methodName: 'oldApiVersionProvider')]
    public function testHandleRefusesTheFolderTypeBeforeApi8(int $apiVersion): void
    {
        $response = $this->mock(ResponseInterface::class);
        $output   = $this->mock(ApiOutputInterface::class);
        $stream   = $this->mock(StreamInterface::class);

        $output->shouldReceive('error')
            ->with($apiVersion, ErrorCodeEnum::BAD_REQUEST, 'Bad Request: folder', 'search_rules', 'type')
            ->once()
            ->andReturn('error-result');
        $response->shouldReceive('getBody')->withNoArgs()->once()->andReturn($stream);
        $stream->shouldReceive('write')->with('error-result')->once();

        $subject = new SearchRulesMethod(
            $this->mock(ConfigContainerInterface::class),
            $this->mock(ModelFactoryInterface::class)
        );

        $this->assertSame(
            $response,
            $subject->handle(
                $this->mock(GatekeeperInterface::class),
                $response,
                $output,
                ['filter' => 'folder', 'api_format' => 'json', 'auth' => 'some-auth'],
                $this->mock(User::class),
                $apiVersion
            )
        );
    }
}

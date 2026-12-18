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
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Method\Api8\ShareCreate8Method;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Authorization\Check\FunctionCheckerInterface;
use Ampache\Module\Share\ShareCreatorInterface;
use Ampache\Module\User\PasswordGeneratorInterface;
use Ampache\Repository\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class ShareCreate6MethodTest extends MockeryTestCase
{
    /**
     *
     * @return array<string, array{0: string}>
     */
    public static function typeProvider(): array
    {
        return [
            'album_disk' => ['album_disk'],
            'search' => ['search'],
        ];
    }

    public function testHandleKeepsTheTypeErrorOfApi8(): void
    {
        $response = $this->mock(ResponseInterface::class);
        $output   = $this->mock(ApiOutputInterface::class);

        $this->expectTypeError(8, 'nonsense', $output, $response);

        $subject = new ShareCreate8Method(
            $this->config(),
            $this->mock(FunctionCheckerInterface::class),
            $this->mock(PasswordGeneratorInterface::class),
            $this->mock(ShareCreatorInterface::class)
        );

        $this->assertSame(
            $response,
            $subject->handle(
                $this->mock(GatekeeperInterface::class),
                $response,
                $output,
                ['type' => 'nonsense', 'filter' => '5', 'api_format' => 'json', 'auth' => 'some-auth'],
                $this->mock(User::class),
                8
            )
        );
    }

    #[DataProvider(methodName: 'typeProvider')]
    public function testHandleRefusesATypeOutsideTheOriginalSetBelowApi8(string $type): void
    {
        $response = $this->mock(ResponseInterface::class);
        $output   = $this->mock(ApiOutputInterface::class);

        $this->expectTypeError(6, $type, $output, $response);

        $subject = new ShareCreate6Method(
            $this->config(),
            $this->mock(FunctionCheckerInterface::class),
            $this->mock(PasswordGeneratorInterface::class),
            $this->mock(ShareCreatorInterface::class)
        );

        $this->assertSame(
            $response,
            $subject->handle(
                $this->mock(GatekeeperInterface::class),
                $response,
                $output,
                ['type' => $type, 'filter' => '5', 'api_format' => 'json', 'auth' => 'some-auth'],
                $this->mock(User::class),
                6
            )
        );
    }

    public function testHandleTreatsAnEmptyFilterAsMissingInApi6(): void
    {
        $subject = new ShareCreate6Method(
            $this->config(),
            $this->mock(FunctionCheckerInterface::class),
            $this->mock(PasswordGeneratorInterface::class),
            $this->mock(ShareCreatorInterface::class)
        );

        $this->expectException(RequestParamMissingException::class);
        $this->expectExceptionMessage('Bad Request: filter');

        $subject->handle(
            $this->mock(GatekeeperInterface::class),
            $this->mock(ResponseInterface::class),
            $this->mock(ApiOutputInterface::class),
            ['type' => 'song', 'filter' => '', 'api_format' => 'json', 'auth' => 'some-auth'],
            $this->mock(User::class),
            6
        );
    }

    private function config(): ConfigContainerInterface
    {
        $config = $this->mock(ConfigContainerInterface::class);
        $config->shouldReceive('get')->with(ConfigurationKeyEnum::SHARE)->andReturnTrue();
        $config->shouldReceive('get')->with(ConfigurationKeyEnum::SHARE_EXPIRE)->andReturn(7);

        return $config;
    }

    private function expectTypeError(int $apiVersion, string $type, ApiOutputInterface $output, ResponseInterface $response): void
    {
        $stream = $this->mock(StreamInterface::class);

        $output->shouldReceive('error')
            ->with($apiVersion, ErrorCodeEnum::BAD_REQUEST, 'Bad Request: ' . $type, 'share_create', 'type')
            ->once()
            ->andReturn('error-result');
        $response->shouldReceive('getBody')->withNoArgs()->once()->andReturn($stream);
        $stream->shouldReceive('write')->with('error-result')->once();
    }
}

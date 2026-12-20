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
use Ampache\Module\Api\Api;
use Ampache\Module\Api\Api5;
use Ampache\Module\Api\Api6;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\User\Tracking\UserTrackerInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class PingMethodTest extends MockeryTestCase
{
    /**
     * @return array<string, array{0: int, 1: ?string, 2: string}>
     */
    public static function versionProvider(): array
    {
        return [
            'api5 without a version' => [5, null, Api5::$version_numeric],
            'api5 with a bare major' => [5, '5', Api5::$version_numeric],
            'api5 with a numeric' => [5, '350001', Api5::$version_numeric],
            'api5 with an empty version' => [5, '', Api5::$version_numeric],
            'api6 with an empty version' => [6, '', Api6::$version_numeric],
            'api8 with an empty version' => [8, '', Api::$version_numeric],
            'api6 without a version' => [6, null, Api6::$version_numeric],
            'api6 with a bare major' => [6, '6', Api6::$version_numeric],
            'api6 with a numeric' => [6, '600000', Api6::$version_numeric],
            'api8 without a version' => [8, null, Api::$version_numeric],
            'api8 with a numeric' => [8, '800000', Api::$version_numeric],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('versionProvider')]
    public function testPingReportsTheNumericVersionUpToApi6(int $apiVersion, ?string $requested, string $expected): void
    {
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $response = $this->mock(ResponseInterface::class);
        $output   = $this->mock(ApiOutputInterface::class);
        $stream   = $this->mock(StreamInterface::class);
        $config   = $this->mock(ConfigContainerInterface::class);

        $config->shouldReceive('get')->with('version')->andReturn('8.6.0');
        $response->shouldReceive('getBody')->andReturn($stream);
        $stream->shouldReceive('write')->once();

        $reported = null;
        $output->shouldReceive('keyedArray')
            ->once()
            ->andReturnUsing(static function (int $version, array $results) use (&$reported): string {
                $reported = $results['version'];

                return '';
            });

        $input = ['api_format' => 'json'];
        if ($requested !== null) {
            $input['version'] = $requested;
        }

        (new PingMethod($config, $this->mock(UserRepositoryInterface::class), $this->mock(UserTrackerInterface::class)))->handle(
            $this->mock(GatekeeperInterface::class),
            $response,
            $output,
            $input,
            $this->mock(User::class),
            $apiVersion
        );

        $this->assertSame($expected, $reported);
    }
}

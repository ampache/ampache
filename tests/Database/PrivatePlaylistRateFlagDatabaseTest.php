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

namespace Ampache\Database;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\Api8\Flag8Method;
use Ampache\Module\Api\Method\Api8\Rate8Method;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Repository\Model\User;
use Mockery;
use Psr\Http\Message\ResponseInterface;

/**
 * A rating or a flag cannot be written onto a private playlist the caller cannot see.
 */
class PrivatePlaylistRateFlagDatabaseTest extends SearchDatabaseTestCase
{
    public function testFlagRefusesSomeoneElsesPrivatePlaylist(): void
    {
        $this->expectException(ResultEmptyException::class);

        $this->flag()->handle(...$this->arguments(['filter' => (string) $this->privatePlaylist(), 'type' => 'playlist', 'flag' => '1']));
    }

    public function testNothingIsWrittenWhenARateIsRefused(): void
    {
        $playlist = $this->privatePlaylist();

        try {
            $this->rate()->handle(...$this->arguments(['filter' => (string) $playlist, 'type' => 'playlist', 'rating' => '5']));
        } catch (ResultEmptyException) {
        }

        self::assertSame(0, (int) self::$pdo->query('SELECT COUNT(*) FROM `rating` WHERE `object_type` = \'playlist\' AND `object_id` = ' . $playlist)->fetchColumn());
    }

    public function testRateRefusesSomeoneElsesPrivatePlaylist(): void
    {
        $this->expectException(ResultEmptyException::class);

        $this->rate()->handle(...$this->arguments(['filter' => (string) $this->privatePlaylist(), 'type' => 'playlist', 'rating' => '5']));
    }

    /**
     * @param array<string, string> $input
     * @return array{GatekeeperInterface, ResponseInterface, ApiOutputInterface, array<string, string>, User, int}
     */
    private function arguments(array $input): array
    {
        $user         = Mockery::mock(User::class);
        $user->access = AccessLevelEnum::GUEST->value;
        $user->shouldReceive('getId')->andReturn(5);

        return [
            Mockery::mock(GatekeeperInterface::class),
            Mockery::mock(ResponseInterface::class),
            Mockery::mock(ApiOutputInterface::class),
            $input + ['api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            8,
        ];
    }

    private function config(): ConfigContainerInterface
    {
        $config = Mockery::mock(ConfigContainerInterface::class);
        $config->shouldReceive('get')->with(ConfigurationKeyEnum::RATINGS)->andReturn(true);

        return $config;
    }

    private function flag(): Flag8Method
    {
        return new Flag8Method($this->config());
    }

    private function privatePlaylist(): int
    {
        return self::insert('playlist', ['name' => 'Private of 7', 'user' => 7, 'type' => 'private']);
    }

    private function rate(): Rate8Method
    {
        return new Rate8Method($this->config());
    }
}

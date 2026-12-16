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
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\Api8\Handshake8Method;
use Ampache\Module\Api\Method\ApiSessionMinter;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Authorization\Check\NetworkCheckerInterface;
use Ampache\Module\User\Tracking\UserTrackerInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserRepositoryInterface;
use Mockery;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * A stale timestamp is refused the same way whether or not the account exists.
 */
class HandshakeTimestampDatabaseTest extends SearchDatabaseTestCase
{
    public function testAStaleTimestampGivesTheSameAnswerForAnUnknownAndAKnownAccount(): void
    {
        self::insert('user', ['username' => 'known', 'access' => 25, 'disabled' => 0]);

        self::assertSame($this->messageFor('known'), $this->messageFor('nobody-at-all'));
        self::assertStringContainsString('timestamp is out of range', $this->messageFor('nobody-at-all'));
    }

    private function messageFor(string $username): string
    {
        $message = '';
        $output  = Mockery::mock(ApiOutputInterface::class);
        $output->shouldReceive('error')->andReturnUsing(
            static function (int $version, mixed $code, string $text) use (&$message): string {
                $message = $text;

                return 'written';
            }
        );

        $stream = Mockery::mock(StreamInterface::class);
        $stream->shouldReceive('write');
        $response = Mockery::mock(ResponseInterface::class);
        $response->shouldReceive('getBody')->andReturn($stream);

        $subject = new Handshake8Method(
            new ApiSessionMinter(),
            Mockery::mock(ConfigContainerInterface::class)->shouldIgnoreMissing(),
            Mockery::mock(NetworkCheckerInterface::class)->shouldReceive('check')->andReturnTrue()->getMock(),
            Mockery::mock(UserRepositoryInterface::class)->shouldIgnoreMissing(),
            Mockery::mock(UserTrackerInterface::class)->shouldIgnoreMissing(),
        );

        $subject->handle(
            Mockery::mock(GatekeeperInterface::class),
            $response,
            $output,
            ['user' => $username, 'auth' => 'whatever', 'timestamp' => time() - 7200, 'version' => '800000', 'api_format' => 'json'],
            Mockery::mock(User::class),
            8
        );

        // the server clock is part of the text, so only the part before it is compared
        return (string) preg_replace('/\(timestamp:.*$/', '', $message);
    }
}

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

use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\BookmarkRepositoryInterface;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class BookmarksMethodTest extends MockeryTestCase
{
    public function testApi6HandsLimitOffsetAndCountToTheOutput(): void
    {
        $output = $this->mock(ApiOutputInterface::class);
        $output->shouldReceive('setOffset')->with(6, 2)->once();
        $output->shouldReceive('setLimit')->with(6, 1)->once();
        $output->shouldReceive('setCount')->with(6, 3)->once();
        $output->shouldReceive('bookmarks')->with(6, [4, 5, 6], 'some-auth', false)->once()->andReturn('result');

        $this->callHandler($output, 6, ['offset' => 2, 'limit' => 1]);
    }

    public function testApi8HandsLimitOffsetAndCountToTheOutput(): void
    {
        $output = $this->mock(ApiOutputInterface::class);
        $output->shouldReceive('setOffset')->with(8, 2)->once();
        $output->shouldReceive('setLimit')->with(8, 1)->once();
        $output->shouldReceive('setCount')->with(8, 3)->once();
        $output->shouldReceive('bookmarks')->with(8, [4, 5, 6], 'some-auth', false)->once()->andReturn('result');

        $this->callHandler($output, 8, ['offset' => 2, 'limit' => 1]);
    }

    /**
     * @param array<string, int> $input
     */
    private function callHandler(ApiOutputInterface $output, int $apiVersion, array $input): void
    {
        $repository = $this->mock(BookmarkRepositoryInterface::class);
        $repository->shouldReceive('getByUser')->once()->andReturn([4, 5, 6]);

        $stream = $this->mock(StreamInterface::class);
        $stream->shouldReceive('write')->with('result')->once();
        $response = $this->mock(ResponseInterface::class);
        $response->shouldReceive('getBody')->andReturn($stream);

        (new BookmarksMethod($repository))->handle(
            $this->mock(GatekeeperInterface::class),
            $response,
            $output,
            $input + ['api_format' => 'json', 'auth' => 'some-auth'],
            $this->mock(User::class),
            $apiVersion
        );
    }
}

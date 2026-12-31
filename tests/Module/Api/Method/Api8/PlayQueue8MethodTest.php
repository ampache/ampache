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

namespace Ampache\Module\Api\Method\Api8;

use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserPlaylistRepositoryInterface;
use Mockery\MockInterface;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class PlayQueue8MethodTest extends MockeryTestCase
{
    private UserPlaylistRepositoryInterface|MockInterface $repository;
    private PlayQueue8Method $subject;

    /**
     * @return array<string, array{0: string, 1: ?string, 2: string}>
     */
    public static function filterProvider(): array
    {
        return [
            'an id finds the queue of that user' => ['12', 'My Phone/1', 'My Phone/1'],
            'an unknown id falls back to a client of that name' => ['99', null, '99'],
            'a name is the client' => ['Desk', null, 'Desk'],
        ];
    }

    #[DataProvider('filterProvider')]
    public function testFilterNamesTheQueueByIdOrByClient(string $filter, ?string $byId, string $expectedClient): void
    {
        $user     = $this->mock(User::class);
        $response = $this->mock(ResponseInterface::class);
        $output   = $this->mock(ApiOutputInterface::class);
        $body     = $this->mock(StreamInterface::class);

        $user->shouldReceive('getId')->andReturn(3);

        if (ctype_digit($filter)) {
            $this->repository->shouldReceive('getClientById')->with(3, (int) $filter)->once()->andReturn($byId);
        }

        $this->repository->shouldReceive('getItems')->with(3, $expectedClient)->once()->andReturn([
            ['object_type' => 'song', 'object_id' => 2, 'track' => 1, 'current_track' => 1, 'current_time' => 5],
        ]);
        $this->repository->shouldReceive('getQueueId')->with(3, $expectedClient)->once()->andReturn(12);
        $this->repository->shouldReceive('getName')->once()->andReturn(null);
        $this->repository->shouldReceive('getTime')->once()->andReturn(100);

        $output->shouldReceive('playQueues')
            ->withArgs(static fn(int $version, array $queues, bool $object): bool => $queues[0]['id'] === 12 && $queues[0]['client'] === $expectedClient && $object === false)
            ->once()
            ->andReturn('queue');
        $response->shouldReceive('getBody')->andReturn($body);
        $body->shouldReceive('write')->with('queue')->once();

        $this->subject->handle(
            $this->mock(GatekeeperInterface::class),
            $response,
            $output,
            ['filter' => $filter, 'api_format' => 'json', 'auth' => 'a'],
            $user,
            8
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $this->repository = $this->mock(UserPlaylistRepositoryInterface::class);
        $this->subject    = new PlayQueue8Method($this->repository);
    }
}

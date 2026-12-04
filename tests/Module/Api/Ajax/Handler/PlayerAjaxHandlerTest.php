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
 */

namespace Ampache\Module\Api\Ajax\Handler;

use Ampache\Config\AmpConfig;
use Ampache\Module\Util\AjaxUriRetrieverInterface;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserPlaylistRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PlayerAjaxHandlerTest extends TestCase
{
    private UserPlaylistRepositoryInterface&MockObject $repository;
    private RequestParserInterface&MockObject $requestParser;
    private PlayerAjaxHandler $subject;
    private User&MockObject $user;

    public function testSaveQueueDoesNothingWhenTheUserTurnedItOff(): void
    {
        AmpConfig::set('webplayer_save_queue', false, true);
        $this->request(['action' => 'save_queue', 'items' => 'song:5']);

        $this->repository->expects($this->never())->method('clear');
        $this->repository->expects($this->never())->method('addItems');

        ob_start();
        $this->subject->handle($this->user);
        $this->assertSame('', ob_get_clean());
    }

    public function testSaveQueueIgnoresAGuest(): void
    {
        $guest = $this->createMock(User::class);
        $guest->method('getId')->willReturn(-1);
        $this->request(['action' => 'save_queue', 'items' => 'song:5']);

        $this->repository->expects($this->never())->method('clear');

        ob_start();
        $this->subject->handle($guest);
        $this->assertSame('', ob_get_clean());
    }

    public function testSaveQueueStoresValidItemsAndCurrentPosition(): void
    {
        $this->request(['action' => 'save_queue', 'items' => 'song:5,bogus:9,video:x,podcast_episode:7,song:0,random:album:12,random:Bad!:3,democratic:4', 'current' => '2', 'time' => '99999']);

        $this->repository->method('getName')->willReturn('Mine');
        $this->repository->expects($this->once())->method('clear')->with(3, 'Ampache Web');
        $this->repository->expects($this->once())->method('addItems')->with(
            3,
            'Ampache Web',
            $this->anything(),
            [
                ['object_type' => 'song', 'object_id' => 5, 'track' => 1],
                ['object_type' => 'podcast_episode', 'object_id' => 7, 'track' => 2],
                ['object_type' => 'random', 'object_id' => 12, 'track' => 3, 'random_type' => 'album'],
                ['object_type' => 'democratic', 'object_id' => 4, 'track' => 4],
            ]
        );
        $this->repository->expects($this->once())->method('setName')->with(3, 'Ampache Web', 'Mine');
        $this->repository->expects($this->once())->method('setCurrentByTrack')->with(3, 'Ampache Web', 'podcast_episode', 2, 65535);

        $this->assertSame('{"saved":4}', $this->handleRequest());
    }

    public function testSaveQueueWithNoItemsClearsTheQueue(): void
    {
        $this->request(['action' => 'save_queue', 'items' => '']);

        $this->repository->expects($this->once())->method('clear')->with(3, 'Ampache Web');
        $this->repository->expects($this->never())->method('addItems');

        $this->assertSame('{"saved":0}', $this->handleRequest());
    }

    protected function setUp(): void
    {
        AmpConfig::set('web_path', '', true);
        AmpConfig::set('webplayer_save_queue', true, true);
        $this->requestParser = $this->createMock(RequestParserInterface::class);
        $this->repository    = $this->createMock(UserPlaylistRepositoryInterface::class);
        $this->user          = $this->createMock(User::class);
        $this->user->method('getId')->willReturn(3);

        $this->subject = new PlayerAjaxHandler(
            $this->repository,
            $this->requestParser,
            $this->createMock(AjaxUriRetrieverInterface::class),
        );
    }

    private function handleRequest(): string
    {
        ob_start();
        $this->subject->handle($this->user);

        return (string) ob_get_clean();
    }

    /**
     * @param array<string, string> $values
     */
    private function request(array $values): void
    {
        $this->requestParser->method('getFromRequest')
            ->willReturnCallback(static fn(string $key): string => $values[$key] ?? '');
    }
}

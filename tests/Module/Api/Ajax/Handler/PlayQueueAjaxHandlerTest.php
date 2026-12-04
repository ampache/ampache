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

namespace Ampache\Module\Api\Ajax\Handler;

use Ampache\Config\AmpConfig;
use Ampache\Module\Util\AjaxUriRetrieverInterface;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserPlaylistRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class PlayQueueAjaxHandlerTest extends TestCase
{
    private mixed $previousContainer = null;
    private UserPlaylistRepositoryInterface&MockObject $repository;

    /** @var array<string, string> */
    private array $request = [];

    private PlayQueueAjaxHandler $subject;
    private User&MockObject $user;

    public function testAGuestCannotEdit(): void
    {
        $guest = $this->createMock(User::class);
        $guest->method('getId')->willReturn(-1);
        $this->request = ['action' => 'delete', 'client' => 'phone'];
        $this->repository->expects($this->never())->method('clear');

        ob_start();
        $this->subject->handle($guest);
        self::assertStringNotContainsString('play_queues_content', (string) ob_get_clean());
    }

    public function testDeleteClearsOnlyTheNamedQueueOfTheSignedInUser(): void
    {
        $this->request = ['action' => 'delete', 'client' => 'phone'];
        $this->repository->expects($this->once())->method('clear')->with(3, 'phone');
        $this->repository->method('getQueues')->willReturn([]);

        self::assertStringContainsString('play_queues_content', $this->handleRequest());
    }

    public function testRemoveItemPassesTheTrackNumber(): void
    {
        $this->request = ['action' => 'remove_item', 'client' => 'phone', 'track' => '4'];
        $this->repository->expects($this->once())->method('removeItem')->with(3, 'phone', 4);
        $this->repository->method('getQueues')->willReturn([]);

        $this->handleRequest();
    }

    public function testRenameStoresTheNameAndRefreshesTheList(): void
    {
        $this->request = ['action' => 'rename', 'client' => 'Ampache Web', 'name' => '  Road trip '];
        $this->repository->expects($this->once())->method('setName')->with(3, 'Ampache Web', 'Road trip');
        $this->repository->method('getQueues')->willReturn([['client' => 'Ampache Web', 'name' => 'Road trip', 'time' => 100, 'count' => 1]]);
        $this->repository->method('getQueueItems')->willReturn([
            ['object_type' => 'random', 'object_id' => 2, 'random_type' => 'album', 'track' => 1, 'current_track' => 0, 'current_time' => 0],
        ]);

        $output = $this->handleRequest();

        self::assertStringContainsString('play_queues_content', $output);
        self::assertStringContainsString('Road trip', $output);
        self::assertStringContainsString('Random (album)', $output);
    }

    public function testUnknownActionAndMissingClientChangeNothing(): void
    {
        $this->repository->expects($this->never())->method('clear');
        $this->repository->expects($this->never())->method('setName');
        $this->repository->expects($this->never())->method('removeItem');

        $this->request = ['action' => 'explode', 'client' => 'phone'];
        self::assertStringNotContainsString('play_queues_content', $this->handleRequest());

        $this->request = ['action' => 'delete', 'client' => ''];
        self::assertStringNotContainsString('play_queues_content', $this->handleRequest());
    }

    protected function setUp(): void
    {
        AmpConfig::set('web_path', '', true);
        $this->previousContainer = $GLOBALS['dic'] ?? null;
        $uri                     = $this->createMock(AjaxUriRetrieverInterface::class);
        $uri->method('getAjaxUri')->willReturn('/server/ajax.server.php');
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(static fn(string $id): object => $id === LoggerInterface::class ? new NullLogger() : $uri);
        $GLOBALS['dic']   = $container;
        $this->repository = $this->createMock(UserPlaylistRepositoryInterface::class);
        $this->user       = $this->createMock(User::class);
        $this->user->method('getId')->willReturn(3);

        $requestParser = $this->createMock(RequestParserInterface::class);
        $requestParser->method('getFromRequest')->willReturnCallback(fn(string $key): string => $this->request[$key] ?? '');

        $this->subject = new PlayQueueAjaxHandler($requestParser, $this->repository, $this->createMock(LibraryItemLoaderInterface::class));
    }

    protected function tearDown(): void
    {
        $GLOBALS['dic'] = $this->previousContainer;
    }

    private function handleRequest(): string
    {
        ob_start();
        $this->subject->handle($this->user);

        return (string) ob_get_clean();
    }
}

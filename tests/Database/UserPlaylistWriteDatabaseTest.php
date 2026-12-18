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

use Ampache\DatabaseTestCase;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Module\Playback\User_Playlist;
use Ampache\Module\System\Update\Migration\V8\Migration851004;
use Ampache\Module\System\Update\Migration\V8\Migration851005;
use Ampache\Repository\UserPlaylistRepository;
use Ampache\Repository\UserPlaylistRepositoryInterface;
use Psr\Container\ContainerInterface;

/**
 * A user keeps one saved queue per client, each with its own position and an optional name.
 */
class UserPlaylistWriteDatabaseTest extends DatabaseTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // the seed schema predates the name column, so the test applies the migration that adds it, twice
        (new Migration851004(new DbaDatabaseConnection()))->migrate();
        (new Migration851004(new DbaDatabaseConnection()))->migrate();
        (new Migration851005(new DbaDatabaseConnection()))->migrate();
        (new Migration851005(new DbaDatabaseConnection()))->migrate();
    }

    public function testAPlaylistWithoutAClientTakesTheUsersLatestQueue(): void
    {
        $repository = $this->repository();
        $repository->addItems(1, 'phone', 100, [$this->item(10, 1)]);
        $repository->addItems(1, 'web', 200, [$this->item(20, 1)]);

        $previous  = $GLOBALS['dic'] ?? null;
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->with(UserPlaylistRepositoryInterface::class)->willReturn($repository);
        $GLOBALS['dic'] = $container;

        try {
            self::assertSame('web', new User_Playlist(1)->client);
            self::assertSame('', new User_Playlist(3)->client);
            self::assertSame([], new User_Playlist(3)->get_items());
        } finally {
            $GLOBALS['dic'] = $previous;
        }
    }

    public function testClearingOneQueueLeavesTheOthers(): void
    {
        $repository = $this->repository();
        $repository->addItems(1, 'web', 100, [$this->item(10, 1)]);
        $repository->addItems(1, 'phone', 200, [$this->item(20, 1)]);

        $repository->clear(1, 'web');

        self::assertSame(['phone'], array_column($repository->getQueues(1), 'client'));
    }

    public function testQueuesListNewestFirstWithNameAndSize(): void
    {
        $repository = $this->repository();
        $repository->addItems(1, 'web', 100, [$this->item(1, 1), $this->item(2, 2), $this->item(3, 3)]);
        $repository->addItems(1, 'phone', 200, [$this->item(4, 1)]);
        $repository->setName(1, 'web', 'Road trip');

        $queues = $repository->getQueues(1);
        // every queue carries its own numeric id, which depends on what was created before it
        foreach ($queues as $queue) {
            self::assertGreaterThan(0, $queue['id']);
        }

        self::assertSame(
            [
                ['client' => 'phone', 'name' => null, 'time' => 200, 'count' => 1],
                ['client' => 'web', 'name' => 'Road trip', 'time' => 100, 'count' => 3],
            ],
            array_map(static function (array $queue): array {
                unset($queue['id']);

                return $queue;
            }, $queues)
        );
        self::assertSame('Road trip', $repository->getName(1, 'web'));
        self::assertNull($repository->getName(1, 'phone'));

        $repository->setName(1, 'web', '');
        self::assertNull($repository->getName(1, 'web'));
    }

    public function testRandomAndDemocraticItemsAreKeptButHiddenFromMediaReaders(): void
    {
        $repository = $this->repository();
        $repository->addItems(1, 'web', 100, [
            $this->item(10, 1),
            ['object_type' => 'random', 'object_id' => 7, 'track' => 2, 'random_type' => 'album'],
            ['object_type' => 'democratic', 'object_id' => 3, 'track' => 3],
        ]);
        $repository->setCurrentByTrack(1, 'web', 'random', 2, 0);

        self::assertSame([['song', 10]], array_map(static fn(array $row): array => [$row['object_type'], (int) $row['object_id']], $repository->getItems(1, 'web')));
        self::assertSame([], $repository->getCurrentRow(1, 'web'));
        self::assertSame(1, $repository->getQueues(1)[0]['count']);
        self::assertSame(3, $repository->getQueues(1, true)[0]['count']);

        $all = $repository->getQueueItems(1, 'web');
        self::assertSame(['song', 'random', 'democratic'], array_column($all, 'object_type'));
        self::assertSame([null, 'album', null], array_column($all, 'random_type'));
        self::assertSame(1, (int) $all[1]['current_track']);

        $repository->addItems(1, 'solo', 300, [['object_type' => 'random', 'object_id' => 0, 'track' => 1, 'random_type' => 'catalog']]);
        self::assertSame('web', $repository->getLatestClient(1));
        self::assertSame('solo', $repository->getLatestClient(1, true));
    }

    public function testRemovingAnItemClosesTheGapAndKeepsTheCurrentOne(): void
    {
        $repository = $this->repository();
        $repository->addItems(1, 'web', 100, [$this->item(10, 1), $this->item(20, 2), $this->item(30, 3), $this->item(40, 4)]);
        $repository->setCurrentByTrack(1, 'web', 'song', 3, 42);

        self::assertTrue($repository->removeItem(1, 'web', 2));
        self::assertFalse($repository->removeItem(1, 'web', 9));

        $items = $repository->getItems(1, 'web');
        self::assertSame([[1, 10], [2, 30], [3, 40]], array_map(static fn(array $row): array => [(int) $row['track'], (int) $row['object_id']], $items));
        self::assertSame(['30', 1, 42], [(string) $repository->getCurrentRow(1, 'web')['object_id'], (int) $repository->getCurrentRow(1, 'web')['current_track'], (int) $repository->getCurrentRow(1, 'web')['current_time']]);
    }

    public function testTheCurrentItemOfOneClientDoesNotTouchAnother(): void
    {
        $repository = $this->repository();
        $repository->addItems(1, 'web', 100, [$this->item(10, 1), $this->item(20, 2)]);
        $repository->addItems(1, 'phone', 200, [$this->item(10, 1), $this->item(20, 2)]);

        $repository->setCurrentByObject(1, 'web', 'song', 20, 30);
        $repository->setCurrentByObject(1, 'phone', 'song', 10, 5);

        self::assertSame(20, (int) $repository->getCurrentRow(1, 'web')['object_id']);
        self::assertSame(30, (int) $repository->getCurrentRow(1, 'web')['current_time']);
        self::assertSame(10, (int) $repository->getCurrentRow(1, 'phone')['object_id']);

        $repository->clearCurrent(1, 'web');
        self::assertSame([], $repository->getCurrentRow(1, 'web'));
        self::assertSame(10, (int) $repository->getCurrentRow(1, 'phone')['object_id']);
    }

    public function testTheLatestClientIsTheNewestNotTheFirstByName(): void
    {
        $repository = $this->repository();
        $repository->addItems(1, 'aaa-old', 100, [$this->item(1, 1)]);
        $repository->addItems(1, 'zzz-new', 200, [$this->item(2, 1)]);
        $repository->addItems(2, 'other-user', 900, [$this->item(3, 1)]);

        self::assertSame('zzz-new', $repository->getLatestClient(1));
        self::assertSame('', $repository->getLatestClient(3));
    }

    public function testTwoSavesInTheSameSecondKeepTheLastWriter(): void
    {
        $repository = $this->repository();
        $repository->addItems(1, 'web', 100, [$this->item(10, 1), $this->item(11, 2)]);
        $repository->addItems(1, 'web', 100, [$this->item(20, 1), $this->item(21, 2)]);

        self::assertSame(2, $repository->getCount(1, 'web'));
        self::assertSame([20, 21], array_map(static fn(array $row): int => (int) $row['object_id'], $repository->getItems(1, 'web')));
    }

    protected function setUp(): void
    {
        self::$pdo->exec('DELETE FROM `user_playlist`');
    }

    /**
     * @return array{object_type: string, object_id: int, track: int}
     */
    private function item(int $id, int $track): array
    {
        return ['object_type' => 'song', 'object_id' => $id, 'track' => $track];
    }

    private function repository(): UserPlaylistRepository
    {
        return new UserPlaylistRepository(new DbaDatabaseConnection());
    }
}

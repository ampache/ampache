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

use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Repository\UserPlaylistRepository;
use Psr\Log\NullLogger;

/**
 * Rows that point at a deleted object in tables no delete path touches are swept by garbage collection.
 */
class DeletionLeftoversDatabaseTest extends SearchDatabaseTestCase
{
    public function testCollectionMembersOfDeletedObjectsAreDropped(): void
    {
        $song       = self::insert('song', ['file' => '/q2.mp3', 'catalog' => 1]);
        $collection = self::insert('collection', ['name' => 'Members', 'user' => self::insert('user', ['username' => 'collowner', 'password' => 'x']), 'type' => 'public']);
        self::insert('collection_map', ['collection' => $collection, 'object_id' => $song, 'object_type' => 'song', 'track' => 1]);
        self::insert('collection_map', ['collection' => $collection, 'object_id' => 990040, 'object_type' => 'song', 'track' => 2]);

        $repo = new \Ampache\Repository\CollectionRepository(new DbaDatabaseConnection(), new NullLogger());
        $repo->collectGarbage();

        self::assertSame([$song], array_map(intval(...), self::$pdo->query('SELECT `object_id` FROM `collection_map` WHERE `collection` = ' . $collection)->fetchAll(\PDO::FETCH_COLUMN)));
    }

    public function testPlayQueueEntriesOfDeletedMediaAreDropped(): void
    {
        $song = self::insert('song', ['file' => '/q1.mp3', 'catalog' => 1]);
        foreach ([[1, 'song', $song], [2, 'song', 990030], [3, 'video', 990031], [4, 'live_stream', 990032], [5, 'podcast_episode', 990033]] as [$track, $type, $id]) {
            self::$pdo->exec(sprintf("INSERT INTO `user_playlist` (`playqueue_time`, `playqueue_client`, `user`, `object_type`, `object_id`, `track`) VALUES (1, 'c', 1, '%s', %d, %d)", $type, $id, $track));
        }

        (new UserPlaylistRepository(new DbaDatabaseConnection()))->collectGarbage();

        self::assertSame([$song], array_map(intval(...), self::$pdo->query('SELECT `object_id` FROM `user_playlist`')->fetchAll(\PDO::FETCH_COLUMN)));
    }
}

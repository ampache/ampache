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
use Ampache\Module\Statistics\Stats;
use Ampache\Repository\UserPlaylistRepository;
use Ampache\Repository\UserRepository;
use Psr\Log\NullLogger;

/**
 * Rows that point at a deleted object in tables no delete path touches are swept by garbage collection.
 */
class DeletionLeftoversDatabaseTest extends SearchDatabaseTestCase
{
    public function testBulkSongDeleteArchivesEachSongAndReportsTheAlbumsAndArtistsItTouched(): void
    {
        $one  = self::insert('song', ['file' => '/a1.mp3', 'title' => 'One', 'catalog' => 1, 'album' => 501, 'artist' => 601, 'total_count' => 3, 'total_skip' => 1]);
        $two  = self::insert('song', ['file' => '/a2.mp3', 'title' => 'Two', 'catalog' => 1, 'album' => 501, 'artist' => 602]);
        $kept = self::insert('song', ['file' => '/a3.mp3', 'title' => 'Kept', 'catalog' => 1, 'album' => 0, 'artist' => 0]);

        $touched = (new \Ampache\Repository\SongRepository(new DbaDatabaseConnection(), new NullLogger()))->deleteByIdsWithArchive([$one, $two]);

        self::assertSame([501], $touched['albums']);
        self::assertEqualsCanonicalizing([601, 602], $touched['artists']);
        self::assertSame([$kept], array_map(intval(...), self::$pdo->query("SELECT `id` FROM `song` WHERE `file` LIKE '/a_.mp3'")->fetchAll(\PDO::FETCH_COLUMN)));
        $archived = self::$pdo->query('SELECT `title`, `total_count`, `total_skip`, `album`, `artist` FROM `deleted_song` WHERE `id` = ' . $one)->fetch(\PDO::FETCH_ASSOC);
        self::assertSame(['title' => 'One', 'total_count' => 3, 'total_skip' => 1, 'album' => 501, 'artist' => 601], array_map(static fn($v) => is_numeric($v) ? (int) $v : $v, $archived));
        self::assertSame(2, (int) self::$pdo->query('SELECT COUNT(*) FROM `deleted_song` WHERE `id` IN (' . $one . ', ' . $two . ')')->fetchColumn());
    }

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

    public function testDeletingAnAlbumDiskRemovesItsShouts(): void
    {
        self::insert('user_shout', ['user' => 1, 'object_type' => 'album_disk', 'object_id' => 990060, 'text' => 'c', 'date' => 1]);
        self::insert('user_shout', ['user' => 1, 'object_type' => 'album_disk', 'object_id' => 990061, 'text' => 'c', 'date' => 1]);

        (new \Ampache\Repository\ShoutRepository(new DbaDatabaseConnection(), \Mockery::mock(\Ampache\Repository\UserRepositoryInterface::class), new NullLogger()))->collectGarbage('album_disk', 990060);

        self::assertSame([990061], array_map(intval(...), self::$pdo->query("SELECT `object_id` FROM `user_shout` WHERE `object_type` = 'album_disk' AND `object_id` IN (990060, 990061)")->fetchAll(\PDO::FETCH_COLUMN)));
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

    /** A regression net for the history sweep: orphans go, in several DELETEs, and the plays of a live object stay */
    public function testPlaysOfMissingObjectsGoAndPlaysOfExistingOnesStay(): void
    {
        $song  = self::insert('song', ['file' => '/gc1.mp3', 'catalog' => 1]);
        $album = self::insert('album', ['name' => 'Kept', 'catalog' => 1]);
        foreach ([['song', $song], ['song', 987654], ['album', $album], ['album', 987654]] as [$type, $id]) {
            self::insert('object_count', ['object_type' => $type, 'object_id' => $id, 'date' => 100, 'user' => 1, 'count_type' => 'stream']);
            self::insert('object_count_summary', ['object_type' => $type, 'object_id' => $id, 'user' => 1, 'count_type' => 'stream', 'count' => 3]);
            self::insert('object_count_archive', ['object_type' => $type, 'object_id' => $id, 'date' => 100, 'user' => 1, 'count_type' => 'stream']);
        }
        // more orphans than one DELETE takes
        $rows = array_map(static fn(int $id): string => "('song', " . $id . ", 100, 1, 'stream')", range(900001, 901200));
        self::$pdo->exec('INSERT INTO `object_count_archive` (`object_type`, `object_id`, `date`, `user`, `count_type`) VALUES ' . implode(',', $rows));

        Stats::garbage_collection();

        foreach (['object_count', 'object_count_summary', 'object_count_archive'] as $table) {
            $left = self::$pdo->query('SELECT `object_type`, `object_id` FROM `' . $table . '` ORDER BY `object_type`, `object_id`')->fetchAll(\PDO::FETCH_NUM);
            self::assertSame([['album', $album], ['song', $song]], array_map(static fn(array $row): array => [$row[0], (int) $row[1]], $left), $table);
        }
    }

    /** A regression net for the account sweep: rows of a removed user go, rows of a live user or of -1 and 0 stay */
    public function testRowsOfRemovedUsersGoAndRowsOfLiveOrSystemUsersStay(): void
    {
        $live = self::insert('user', ['username' => 'gc-live', 'password' => 'x', 'access' => 25]);
        foreach ([$live, 424242, -1, 0] as $user) {
            self::insert('object_count', ['object_type' => 'song', 'object_id' => 1, 'date' => 200, 'user' => $user, 'count_type' => 'stream']);
            self::insert('object_count_archive', ['object_type' => 'song', 'object_id' => 1, 'date' => 200, 'user' => $user, 'count_type' => 'stream']);
            self::insert('ip_history', ['user' => $user, 'date' => 200]);
        }

        new UserRepository(new DbaDatabaseConnection(), new NullLogger())->collectGarbage();

        foreach (['object_count', 'object_count_archive', 'ip_history'] as $table) {
            $left = self::$pdo->query('SELECT `user` FROM `' . $table . '` WHERE `date` = 200 ORDER BY `user`')->fetchAll(\PDO::FETCH_COLUMN);
            self::assertSame([-1, 0, $live], array_map(intval(...), $left), $table);
        }
    }

    public function testShoutsOnDeletedPodcastsVideosAndPlaylistsAreDropped(): void
    {
        $song = self::insert('song', ['file' => '/q3.mp3', 'catalog' => 1]);
        foreach ([['song', $song], ['song', 990050], ['podcast', 990051], ['podcast_episode', 990052], ['video', 990053], ['playlist', 990054], ['album_disk', 990055]] as [$type, $id]) {
            self::insert('user_shout', ['user' => 1, 'object_type' => $type, 'object_id' => $id, 'text' => 'c', 'date' => 1]);
        }

        (new \Ampache\Repository\ShoutRepository(new DbaDatabaseConnection(), \Mockery::mock(\Ampache\Repository\UserRepositoryInterface::class), new NullLogger()))->collectGarbage();

        self::assertSame([$song], array_map(intval(...), self::$pdo->query('SELECT `object_id` FROM `user_shout`')->fetchAll(\PDO::FETCH_COLUMN)));
    }
}

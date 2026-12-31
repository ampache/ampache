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
use Ampache\Module\Playback\Stream;
use Ampache\Repository\UserRepository;
use Ampache\Repository\UserRepositoryInterface;
use Psr\Log\NullLogger;

/**
 * A play is one now playing row, whichever of the stream or the web player reports it first.
 */
class NowPlayingRowDatabaseTest extends SongLibraryDatabaseTestCase
{
    public function testFindNowPlayingIdIsNullForAnotherUserOrItem(): void
    {
        Stream::insert_now_playing(4, 1, 200, 'stream-session', 'song');

        self::assertNull(Stream::find_now_playing_id(4, 'song', 2));
        self::assertNull(Stream::find_now_playing_id(5, 'song', 1));
        self::assertNull(Stream::find_now_playing_id(4, 'video', 1));
    }

    public function testFindNowPlayingIdPrefersTheLatestExpiry(): void
    {
        Stream::insert_now_playing(4, 1, 100, 'older', 'song');
        Stream::insert_now_playing(4, 1, 900, 'newer', 'song');

        self::assertSame('newer', Stream::find_now_playing_id(4, 'song', 1));
    }

    public function testFindNowPlayingIdReturnsTheRowTheStreamWrote(): void
    {
        Stream::insert_now_playing(4, 1, 200, 'stream-session', 'song');

        self::assertSame('stream-session', Stream::find_now_playing_id(4, 'Song', 1));
    }

    public function testNowPlayingListsAPlayTheClientAlsoReportsOnceWithTheClientsState(): void
    {
        $this->provide(UserRepositoryInterface::class, new UserRepository(new DbaDatabaseConnection(), new NullLogger()));
        self::$pdo->exec("INSERT INTO `user` (`id`, `username`, `access`) VALUES (1, 'listener', 25)");
        self::$pdo->exec("INSERT INTO `song` (`id`, `file`, `catalog`, `album`, `artist`, `time`, `enabled`) VALUES (4, '/tmp/a.mp3', 1, 1, 1, 200, 1)");
        // the stream row outlives the report, as the stream adds the whole length
        Stream::insert_now_playing(4, 1, 900, 'stream-session', 'song');
        Stream::insert_now_playing(4, 1, 200, 'listener', 'song', null, 30000, 1.0, 'paused');

        $playing = Stream::get_now_playing();

        self::assertCount(1, $playing);
        self::assertSame(['paused', 30000], [$playing[0]['state'], $playing[0]['position_ms']]);
    }

    public function testPauseClearsTheRowTheStreamWrote(): void
    {
        Stream::insert_now_playing(4, 1, 200, 'stream-session', 'song');

        $id = Stream::find_now_playing_id(4, 'song', 1) ?? 'web-session';
        Stream::delete_now_playing($id, 4, 'song', 1);

        self::assertSame(0, (int) self::$pdo->query('SELECT COUNT(*) FROM `now_playing`')->fetchColumn());
    }

    public function testReportingIntoTheFoundRowKeepsOneRowAndSetsItsState(): void
    {
        Stream::insert_now_playing(4, 1, 200, 'stream-session', 'song');

        $id = Stream::find_now_playing_id(4, 'song', 1) ?? 'web-session';
        Stream::insert_now_playing(4, 1, 200, $id, 'song', null, null, null, 'playing');

        self::assertSame(1, (int) self::$pdo->query('SELECT COUNT(*) FROM `now_playing`')->fetchColumn());
        self::assertSame('playing', self::$pdo->query("SELECT `state` FROM `now_playing` WHERE `id` = 'stream-session'")->fetchColumn());
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::$pdo->exec('DELETE FROM `now_playing`; DELETE FROM `user`');
    }
}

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
use Ampache\Module\Api\OpenSubsonic\Handler\PlaybackStateHandler;
use Ampache\Module\Api\OpenSubsonic\OpenSubsonicResponseHandlerInterface;
use Ampache\Module\Api\OpenSubsonic_Json_Data;
use Ampache\Module\Api\OpenSubsonic_Xml_Data;
use Ampache\Module\Database\database_object;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Repository\Model\User;
use Ampache\Repository\SongRepository;
use Ampache\Repository\SongRepositoryInterface;
use Ampache\Repository\UserPlaylistRepository;
use Ampache\Repository\UserPlaylistRepositoryInterface;
use Ampache\Repository\UserRepository;
use Ampache\Repository\UserRepositoryInterface;
use Mockery;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * A saved play queue keeps the current item by its place, even for a song queued twice, after an unknown id or
 * for a save inside 2 s.
 */
class OpenSubsonicPlayQueueIndexDatabaseTest extends DatabaseTestCase
{
    // the unknown id is not queued, so the current song is the second one stored
    public function testAnUnknownIdBeforeTheCurrentItemDoesNotShiftIt(): void
    {
        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $first   = self::insert('song', ['file' => '/three.mp3', 'catalog' => $catalog, 'title' => 'three', 'time' => 200, 'enabled' => 1]);
        $second  = self::insert('song', ['file' => '/four.mp3', 'catalog' => $catalog, 'title' => 'four', 'time' => 200, 'enabled' => 1]);

        $this->save(['c' => 'unknown', 'id' => ['xx-1', 'so-' . $first, 'so-' . $second], 'currentIndex' => '2']);

        self::assertSame([$second, 2, 0], $this->current('unknown'));
    }

    public function testAQueueSentWithoutACurrentItemIsSaved(): void
    {
        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $song    = self::insert('song', ['file' => '/five.mp3', 'catalog' => $catalog, 'title' => 'five', 'time' => 200, 'enabled' => 1]);

        $this->save(['c' => 'nocurrent', 'id' => ['so-' . $song]], 'saveplayqueue');

        self::assertCount(1, (new UserPlaylistRepository(new DbaDatabaseConnection()))->getItems(1, 'nocurrent'));
        self::assertSame([0, 0, 0], $this->current('nocurrent'));
    }

    public function testASaveWithinTwoSecondsKeepsTheCurrentItemAtItsIndex(): void
    {
        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $first   = self::insert('song', ['file' => '/one.mp3', 'catalog' => $catalog, 'title' => 'one', 'time' => 200, 'enabled' => 1]);
        $second  = self::insert('song', ['file' => '/two.mp3', 'catalog' => $catalog, 'title' => 'two', 'time' => 200, 'enabled' => 1]);

        $this->save(['c' => 'test', 'id' => ['so-' . $first, 'so-' . $second, 'so-' . $first], 'currentIndex' => '2', 'position' => '5000']);

        self::assertSame([$first, 3, 5], $this->current('test'));
    }

    // the next class gets a new database, where a row cached by this one would stand in for another object
    protected function tearDown(): void
    {
        database_object::clear_cache();
        parent::tearDown();
    }

    /**
     * @return array{int, int, int} object id, track and second of the current item
     */
    private function current(string $client): array
    {
        $current = (new UserPlaylistRepository(new DbaDatabaseConnection()))->getCurrentRow(1, $client);

        return [(int) ($current['object_id'] ?? 0), (int) ($current['track'] ?? 0), (int) ($current['current_time'] ?? 0)];
    }

    /**
     * @param array<string, mixed> $input
     */
    private function save(array $input, string $action = 'saveplayqueuebyindex'): void
    {
        // the queue was saved a moment ago, so this save skips the now playing update
        self::$pdo->exec("DELETE FROM `user_data` WHERE `user` = 1 AND `key` = 'playqueue_time'");
        self::insert('user_data', ['user' => 1, 'key' => 'playqueue_time', 'value' => (string) time()]);

        $dic = Mockery::mock(ContainerInterface::class);
        $dic->shouldReceive('get')->with(UserPlaylistRepositoryInterface::class)->andReturn(new UserPlaylistRepository(new DbaDatabaseConnection()));
        $dic->shouldReceive('get')->with(SongRepositoryInterface::class)->andReturn(new SongRepository(new DbaDatabaseConnection(), new NullLogger()));
        $dic->shouldReceive('get')->with(UserRepositoryInterface::class)->andReturn(new UserRepository(new DbaDatabaseConnection(), new NullLogger()));
        $dic->shouldReceive('get')->with(LoggerInterface::class)->andReturn(new NullLogger());
        $GLOBALS['dic'] = $dic;

        $responses = Mockery::mock(OpenSubsonicResponseHandlerInterface::class);
        $responses->shouldReceive('responseOutput')->once();
        $user           = Mockery::mock(User::class);
        $user->id       = 1;
        $user->username = 'user';

        (new PlaybackStateHandler($responses, Mockery::mock(OpenSubsonic_Json_Data::class), Mockery::mock(OpenSubsonic_Xml_Data::class)))
            ->{$action}($input, $user);
    }
}

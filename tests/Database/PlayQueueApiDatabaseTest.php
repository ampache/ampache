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
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\Api8\PlayQueue8Method;
use Ampache\Module\Api\Method\Api8\PlayQueueDelete8Method;
use Ampache\Module\Api\Method\Api8\PlayQueueEdit8Method;
use Ampache\Module\Api\Method\Api8\PlayQueueRemove8Method;
use Ampache\Module\Api\Method\Api8\PlayQueues8Method;
use Ampache\Module\Api\Method\Api8\PlayQueueSave8Method;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Module\System\Update\Migration\V8\Migration851004;
use Ampache\Module\System\Update\Migration\V8\Migration851005;
use Ampache\Repository\CollectionRepository;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserPlaylistRepository;
use Mockery;
use Nyholm\Psr7\Response;
use Psr\Log\NullLogger;

/**
 * Saving, reading, editing and deleting a play queue through the API8 methods, against the real table.
 */
class PlayQueueApiDatabaseTest extends DatabaseTestCase
{
    /** @var list<array<mixed>> */
    private array $queues = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        (new Migration851004(new DbaDatabaseConnection()))->migrate();
        (new Migration851005(new DbaDatabaseConnection()))->migrate();
    }

    public function testEditRenamesAndMovesTheResumePointRemoveClosesTheGapAndDeleteEndsIt(): void
    {
        $this->call(PlayQueueSave8Method::class, ['id' => '10,20,30', 'client' => 'web']);

        $edited = $this->call(PlayQueueEdit8Method::class, ['filter' => 'web', 'name' => 'Mix', 'current' => '3', 'position' => '12']);
        self::assertSame(['Mix', 3, 12], [$edited['name'], $edited['current_track'], $edited['current_time']]);

        $removed = $this->call(PlayQueueRemove8Method::class, ['filter' => 'web', 'track' => '1']);
        self::assertSame([20, 30], array_column($removed['contents'], 'id'));
        self::assertSame([1, 2], array_column($removed['contents'], 'track'));
        self::assertSame(2, $removed['current_track']);

        $this->call(PlayQueueDelete8Method::class, ['filter' => 'web']);
        $this->expectException(ResultEmptyException::class);
        $this->call(PlayQueue8Method::class, ['filter' => 'web']);
    }

    public function testNoFilterReadsTheNewestQueueAndTheListIsNewestFirst(): void
    {
        $repository = new UserPlaylistRepository(new DbaDatabaseConnection());
        $repository->addItems(1, 'aaa-old', 100, [['object_type' => 'song', 'object_id' => 1, 'track' => 1]]);
        $repository->addItems(1, 'zzz-new', 200, [['object_type' => 'song', 'object_id' => 2, 'track' => 1], ['object_type' => 'song', 'object_id' => 3, 'track' => 2]]);

        self::assertSame('zzz-new', $this->call(PlayQueue8Method::class, [])['client']);

        $this->call(PlayQueues8Method::class, []);
        self::assertSame(['zzz-new', 'aaa-old'], array_column($this->queues, 'client'));
        self::assertSame([2, 1], array_column($this->queues, 'count'));
        self::assertArrayNotHasKey('contents', $this->queues[0]);
    }

    public function testQueuesBelongToTheirUserAndBadInputIsRefused(): void
    {
        $this->call(PlayQueueSave8Method::class, ['id' => '10', 'client' => 'web'], 1);

        try {
            $this->call(PlayQueue8Method::class, ['filter' => 'web'], 2);
            self::fail('another user read the queue');
        } catch (ResultEmptyException) {
        }

        foreach ([['id' => '10,abc'], ['id' => '10', 'type' => 'album'], ['id' => '10', 'current' => '2'], ['id' => 'album:3']] as $bad) {
            try {
                $this->call(PlayQueueSave8Method::class, $bad + ['client' => 'bad']);
                self::fail('accepted ' . json_encode($bad));
            } catch (RequestParamMissingException) {
            }
        }

        self::assertSame(['web'], array_column((new UserPlaylistRepository(new DbaDatabaseConnection()))->getQueues(1), 'client'));
    }

    public function testSavingAnObjectThatDoesNotExistKeepsTheSavedQueue(): void
    {
        $this->call(PlayQueueSave8Method::class, ['id' => '10,20', 'client' => 'web']);

        try {
            $this->call(PlayQueueSave8Method::class, ['id' => '10,999', 'client' => 'web']);
            self::fail('saved a song that does not exist');
        } catch (ResultEmptyException) {
        }

        self::assertSame(2, $this->call(PlayQueue8Method::class, ['filter' => 'web'])['count']);
    }

    public function testSavingReplacesTheQueueAndKeepsItsNameAndResumePoint(): void
    {
        $this->call(PlayQueueSave8Method::class, ['id' => '10,20,30', 'client' => 'web', 'name' => 'Road trip', 'current' => '2', 'position' => '75']);
        $this->call(PlayQueueSave8Method::class, ['id' => '40,video:50', 'client' => 'web', 'current' => '2', 'position' => '999999']);

        $queue = $this->call(PlayQueue8Method::class, ['filter' => 'web']);

        self::assertSame('Road trip', $queue['name']);
        self::assertSame(2, $queue['count']);
        self::assertSame(2, $queue['current_track']);
        self::assertSame(65535, $queue['current_time']);
        self::assertSame(
            [['track' => 1, 'object_type' => 'song', 'id' => 40], ['track' => 2, 'object_type' => 'video', 'id' => 50]],
            $queue['contents']
        );
    }

    protected function setUp(): void
    {
        foreach ([1, 2, 3, 10, 20, 30, 40] as $id) {
            self::$pdo->exec('INSERT IGNORE INTO `song` (`id`) VALUES (' . $id . ')');
        }

        self::$pdo->exec('INSERT IGNORE INTO `video` (`id`) VALUES (50)');
        self::$pdo->exec('DELETE FROM `user_playlist`');
        $this->queues = [];
    }

    /**
     * @param class-string<MethodInterface> $class
     * @param array<string, string> $input
     * @return array<mixed>
     */
    private function call(string $class, array $input, int $userId = 1): array
    {
        $output = Mockery::mock(ApiOutputInterface::class);
        $output->shouldReceive('playQueues')->andReturnUsing(function (int $version, array $queues, bool $asObject = true): string {
            $this->queues = $queues;

            return 'queues';
        });
        $output->shouldReceive('success')->andReturn('ok');
        $output->shouldReceive('writeEmpty')->andReturn('empty');
        $output->shouldReceive('setOffset', 'setLimit');
        $user = Mockery::mock(User::class);
        $user->shouldReceive('getId')->andReturn($userId);

        $this->queues = [];
        (new $class(new UserPlaylistRepository(new DbaDatabaseConnection()), new CollectionRepository(new DbaDatabaseConnection(), new NullLogger())))->handle(
            Mockery::mock(GatekeeperInterface::class),
            new Response(),
            $output,
            $input + ['api_format' => 'json', 'auth' => 'x'],
            $user,
            8
        );

        return (count($this->queues) === 1 && array_key_exists('client', $this->queues[0])) ? $this->queues[0] : $this->queues;
    }
}

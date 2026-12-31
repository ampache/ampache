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

use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Repository\Model\Share;
use Ampache\Repository\Model\User;
use Ampache\Repository\ShareRepository;
use Mockery;
use Psr\Log\NullLogger;

/**
 * Share counters and expiry are decided by the statement, so a visit can never overshoot the limit.
 */
class ShareWriteDatabaseTest extends SearchDatabaseTestCase
{
    public function testAManagerCanUpdateAnyShareAndClearTheFlags(): void
    {
        $id = $this->share(['user' => 1, 'allow_stream' => 1, 'allow_download' => 1]);

        $share                 = new Share($id);
        $share->allow_stream   = false;
        $share->allow_download = false;
        $this->repository()->update($share, $this->user(2, true));

        self::assertSame(['allow_stream' => 0, 'allow_download' => 0], $this->row($id, ['allow_stream', 'allow_download']));
    }

    public function testAnOrdinaryUserCannotUpdateAnotherUsersShare(): void
    {
        $id = $this->share(['user' => 1, 'description' => 'before', 'max_counter' => 1]);

        $share              = new Share($id);
        $share->description = 'hijacked';
        $share->max_counter = 99;
        $this->repository()->update($share, $this->user(2, false));

        self::assertSame(['description' => 'before', 'max_counter' => 1], $this->row($id, ['description', 'max_counter']));

        $this->repository()->update($share, $this->user(1, false));
        self::assertSame(['description' => 'hijacked', 'max_counter' => 99], $this->row($id, ['description', 'max_counter']));
    }

    public function testGarbageCollectionDropsExpiredAndSpentSharesOnly(): void
    {
        self::$pdo->exec('DELETE FROM `share`');
        $now     = time();
        $expired = $this->share(['expire_days' => 1, 'creation_date' => $now - 3 * 86400]);
        $fresh   = $this->share(['expire_days' => 5, 'creation_date' => $now - 86400]);
        $forever = $this->share(['expire_days' => 0, 'creation_date' => 1]);
        $spent   = $this->share(['max_counter' => 3, 'counter' => 3]);
        $partly  = $this->share(['max_counter' => 3, 'counter' => 2]);
        $nolimit = $this->share(['max_counter' => 0, 'counter' => 99]);

        $this->repository()->collectGarbage();

        $left = self::$pdo->query('SELECT `id` FROM `share` ORDER BY `id`')->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame([$fresh, $forever, $partly, $nolimit], array_map(intval(...), $left));
        self::assertNotContains((string) $expired, $left);
        self::assertNotContains((string) $spent, $left);
    }

    public function testGarbageCollectionDropsSharesOfDeletedObjects(): void
    {
        self::$pdo->exec('DELETE FROM `share`');
        $song = self::insert('song', ['file' => '/sh1.mp3', 'catalog' => 1]);
        $kept = $this->share(['object_type' => 'song', 'object_id' => $song]);
        $this->share(['object_type' => 'song', 'object_id' => 990020]);
        $this->share(['object_type' => 'album_disk', 'object_id' => 990021]);
        $this->share(['object_type' => 'playlist', 'object_id' => 990022]);

        $this->repository()->collectGarbage();

        self::assertSame([$kept], array_map(intval(...), self::$pdo->query('SELECT `id` FROM `share`')->fetchAll(\PDO::FETCH_COLUMN)));
    }

    public function testIdsByUserScopeToTheOwnerUnlessManager(): void
    {
        self::$pdo->exec('DELETE FROM `share`');
        $mine   = $this->share(['user' => 5]);
        $theirs = $this->share(['user' => 6]);

        self::assertSame([$mine], $this->repository()->getIdsByUser($this->user(5, false)));
        self::assertSame([$mine, $theirs], $this->repository()->getIdsByUser($this->user(5, true)));
    }

    public function testMigrateMovesOnlyTheNamedObject(): void
    {
        $song  = $this->share(['object_type' => 'song', 'object_id' => 700]);
        $album = $this->share(['object_type' => 'album', 'object_id' => 700]);

        $this->repository()->migrate('song', 700, 701);

        self::assertSame(701, $this->row($song, ['object_id'])['object_id']);
        self::assertSame(700, $this->row($album, ['object_id'])['object_id']);
    }

    public function testRegisterAccessIsUnlimitedWithNoMaxCounter(): void
    {
        $id = $this->share(['max_counter' => 0, 'counter' => 50]);

        self::assertTrue($this->repository()->registerAccess(new Share($id), new \DateTimeImmutable('@10')));
        self::assertSame(51, $this->row($id, ['counter'])['counter']);
    }

    public function testRegisterAccessStopsAtMaxCounter(): void
    {
        $id    = $this->share(['max_counter' => 2]);
        $share = new Share($id);

        self::assertTrue($this->repository()->registerAccess($share, new \DateTimeImmutable('@1000')));
        self::assertTrue($this->repository()->registerAccess($share, new \DateTimeImmutable('@2000')));
        self::assertFalse($this->repository()->registerAccess($share, new \DateTimeImmutable('@3000')));
        self::assertSame(['counter' => 2, 'lastvisit_date' => 2000], $this->row($id, ['counter', 'lastvisit_date']));
    }

    private function repository(): ShareRepository
    {
        $config = Mockery::mock(ConfigContainerInterface::class);
        $config->shouldReceive('isFeatureEnabled')->andReturn(false);

        return new ShareRepository(new DbaDatabaseConnection(), $config, new NullLogger());
    }

    /**
     * @param list<string> $columns
     * @return array<string, int|string>
     */
    private function row(int $id, array $columns): array
    {
        $row = self::$pdo->query(sprintf('SELECT `%s` FROM `share` WHERE `id` = %d', implode('`, `', $columns), $id))->fetch(\PDO::FETCH_ASSOC);

        return array_map(static fn($value) => is_numeric($value) ? (int) $value : $value, $row);
    }

    /**
     * @param array<string, int|string> $columns
     */
    private function share(array $columns = []): int
    {
        return self::insert('share', $columns + ['user' => 1, 'object_type' => 'song', 'object_id' => $this->song(), 'creation_date' => time()]);
    }

    private function song(): int
    {
        return self::insert('song', ['file' => '/share-' . uniqid() . '.mp3', 'catalog' => 1]);
    }

    private function user(int $id, bool $manager): User
    {
        $user = Mockery::mock(User::class);
        $user->shouldReceive('getId')->andReturn($id);
        $user->shouldReceive('has_access')->andReturn($manager);

        return $user;
    }
}

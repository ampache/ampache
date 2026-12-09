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

namespace Ampache\Repository;

use Ampache\Module\Database\DatabaseConnectionInterface;
use Ampache\Module\Database\Exception\QueryFailedException;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Wanted;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class WantedRepositoryTest extends TestCase
{
    private const string IDLE = " AND `wanted`.`accepted` != 2 AND NOT EXISTS (SELECT 1 FROM `wanted_download` WHERE `wanted_download`.`mbid` = `wanted`.`mbid` AND `wanted_download`.`user` = `wanted`.`user` AND `wanted_download`.`state` IN ('pending', 'downloading'))";

    private DatabaseConnectionInterface&MockObject $connection;
    private LoggerInterface&MockObject $logger;
    private WantedRepository $subject;

    public function testCollectGarbageContinuesAfterAFailedQuery(): void
    {
        $this->connection->expects(static::exactly(3))
            ->method('query')
            ->willThrowException(new QueryFailedException('some-error'));

        $this->logger->expects(static::exactly(3))
            ->method('debug');

        $this->subject->collectGarbage();
    }

    public function testCollectGarbagePerformsCleanup(): void
    {
        $queries = [];

        $this->connection->expects(static::exactly(3))
            ->method('query')
            ->willReturnCallback(function (string $query) use (&$queries): PDOStatement {
                $queries[] = $query;

                return $this->createMock(PDOStatement::class);
            });

        $this->subject->collectGarbage();

        self::assertSame(
            'DELETE FROM `wanted` WHERE `wanted`.`artist` NOT IN (SELECT `artist`.`id` FROM `artist`)',
            $queries[0]
        );
        self::assertSame(
            'DELETE FROM `wanted` WHERE `wanted`.`mbid` IS NOT NULL AND EXISTS (SELECT 1 FROM `album` WHERE `album`.`mbid_group` = `wanted`.`mbid`)' . self::IDLE,
            $queries[1]
        );
        self::assertSame(
            "DELETE FROM `wanted` WHERE `wanted`.`artist` IS NOT NULL AND `wanted`.`name` IS NOT NULL AND EXISTS (SELECT 1 FROM `album` WHERE `album`.`album_artist` = `wanted`.`artist` AND (`album`.`name` = `wanted`.`name` OR LTRIM(CONCAT(COALESCE(`album`.`prefix`, ''), ' ', `album`.`name`)) = `wanted`.`name`))" . self::IDLE,
            $queries[2]
        );
    }

    public function testDeleteByMusicbrainzIdDeletesUser(): void
    {
        $musicBrainzId = 'some-mbid';
        $userId        = 666;

        $user = $this->createMock(User::class);

        $user->expects(static::once())
            ->method('getId')
            ->willReturn($userId);

        $this->connection->expects(static::once())
            ->method('query')
            ->with(
                'DELETE FROM `wanted` WHERE `mbid` = ? AND `user` = ?',
                [$musicBrainzId, $userId]
            );

        $this->subject->deleteByMusicbrainzId($musicBrainzId, $user);
    }

    public function testDeleteByMusicbrainzIdDeletesWithoutUser(): void
    {
        $musicBrainzId = 'some-mbid';

        $this->connection->expects(static::once())
            ->method('query')
            ->with(
                'DELETE FROM `wanted` WHERE `mbid` = ?',
                [$musicBrainzId]
            );

        $this->subject->deleteByMusicbrainzId($musicBrainzId);
    }

    public function testFindAllReturnDataWithoutUserRestriction(): void
    {
        $result = $this->createMock(PDOStatement::class);

        $wantedId = 666;

        $this->connection->expects(static::once())
            ->method('query')
            ->with(
                'SELECT `id` FROM `wanted`',
                []
            )
            ->willReturn($result);

        $result->expects(static::exactly(2))
            ->method('fetchColumn')
            ->willReturn((string) $wantedId, false);

        self::assertSame(
            [$wantedId],
            $this->subject->findAll()
        );
    }

    public function testFindAllReturnDataWithUserRestriction(): void
    {
        $result = $this->createMock(PDOStatement::class);
        $user   = $this->createMock(User::class);

        $wantedId = 666;
        $userId   = 42;

        $user->expects(static::once())
            ->method('getId')
            ->willReturn($userId);

        $this->connection->expects(static::once())
            ->method('query')
            ->with(
                'SELECT `id` FROM `wanted` WHERE `user` = ?',
                [$userId]
            )
            ->willReturn($result);

        $result->expects(static::exactly(2))
            ->method('fetchColumn')
            ->willReturn((string) $wantedId, false);

        self::assertSame(
            [$wantedId],
            $this->subject->findAll($user)
        );
    }

    public function testFindByMusicBrainzIdReturnsNullIfNoEntryWasFound(): void
    {
        $mbid = 'some-mbid';

        $this->connection->expects(static::once())
            ->method('fetchOne')
            ->with(
                'SELECT `id` FROM `wanted` WHERE `mbid` = ?',
                [$mbid]
            )
            ->willReturn(false);

        self::assertNull(
            $this->subject->findByMusicBrainzId($mbid)
        );
    }

    public function testFindByNameReturnsNullIfNoEntryWasFound(): void
    {
        $name = 'some-value';

        $this->connection->expects(static::once())
            ->method('fetchOne')
            ->with(
                'SELECT `id` FROM `wanted` WHERE `name` = ? LIMIT 1',
                [$name]
            )
            ->willReturn(false);

        self::assertNull(
            $this->subject->findByName($name)
        );
    }

    public function testFindReturnsNullIfItemWasNotFound(): void
    {
        $musicBrainzId = 'some-id';
        $userId        = 666;

        $user = $this->createMock(User::class);

        $user->expects(static::once())
            ->method('getId')
            ->willReturn($userId);

        $this->connection->expects(static::once())
            ->method('fetchOne')
            ->with(
                'SELECT `id` FROM `wanted` WHERE `mbid` = ? AND `user` = ? LIMIT 1',
                [$musicBrainzId, $userId]
            )
            ->willReturn(false);

        self::assertNull(
            $this->subject->find($musicBrainzId, $user)
        );
    }

    public function testFindReturnsWantedId(): void
    {
        $musicBrainzId = 'some-id';
        $userId        = 666;
        $wantedId      = 123;

        $user = $this->createMock(User::class);

        $user->expects(static::once())
            ->method('getId')
            ->willReturn($userId);

        $this->connection->expects(static::once())
            ->method('fetchOne')
            ->with(
                'SELECT `id` FROM `wanted` WHERE `mbid` = ? AND `user` = ? LIMIT 1',
                [$musicBrainzId, $userId]
            )
            ->willReturn((string) $wantedId);

        self::assertSame(
            $wantedId,
            $this->subject->find($musicBrainzId, $user)
        );
    }

    public function testGetAcceptedCountReturnsValue(): void
    {
        $value = 1234;

        $this->connection->expects(static::once())
            ->method('fetchOne')
            ->with('SELECT COUNT(`id`) AS `wanted_cnt` FROM `wanted` WHERE `accepted` = 1')
            ->willReturn((string) $value);

        self::assertSame(
            $value,
            $this->subject->getAcceptedCount()
        );
    }

    public function testGetRowsByIdsCastsTheIdsIntoTheStatement(): void
    {
        $result = $this->createMock(PDOStatement::class);

        $this->connection->expects(static::once())
            ->method('query')
            ->with('SELECT * FROM `wanted` WHERE `id` IN (1,0,3)')
            ->willReturn($result);

        $result->expects(static::exactly(2))
            ->method('fetch')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn(['id' => 1], false);

        self::assertSame([['id' => 1]], $this->subject->getRowsByIds([1, 'x', 3]));
    }

    public function testGetRowsByIdsReturnsNothingForAnEmptyList(): void
    {
        $this->connection->expects(static::never())
            ->method('query');

        self::assertSame([], $this->subject->getRowsByIds([]));
    }

    public function testIgnoreSkipsTheRelease(): void
    {
        $this->connection->expects(static::once())
            ->method('query')
            ->with('UPDATE `wanted` SET `accepted` = ? WHERE `mbid` = ?', [2, 'some-mbid']);

        $this->subject->ignore('some-mbid');
    }

    public function testIsInLibraryFallsBackToArtistAndName(): void
    {
        $this->connection->expects(static::exactly(2))
            ->method('fetchOne')
            ->willReturnOnConsecutiveCalls(false, '1');

        static::assertTrue($this->subject->isInLibrary('some-mbid', 42, 'Some Album'));
    }

    public function testIsInLibraryFindsTheReleaseGroup(): void
    {
        $this->connection->expects(static::once())
            ->method('fetchOne')
            ->with('SELECT 1 FROM `album` WHERE `mbid_group` = ? LIMIT 1', ['some-mbid'])
            ->willReturn('1');

        static::assertTrue($this->subject->isInLibrary('some-mbid', null, null));
    }

    public function testIsInLibraryIsFalseWhenNoTitleOfTheArtistMatches(): void
    {
        $statement = $this->createMock(\PDOStatement::class);
        $statement->method('fetchColumn')->willReturnOnConsecutiveCalls('Some Other Album', false);

        $this->connection->method('fetchOne')->willReturn(false);
        $this->connection->method('query')->willReturn($statement);

        static::assertFalse($this->subject->isInLibrary('some-mbid', 42, 'Some Album'));
    }

    public function testIsInLibraryIsFalseWithoutAnArtistToMatchTheNameOn(): void
    {
        $this->connection->expects(static::once())
            ->method('fetchOne')
            ->willReturn(false);

        static::assertFalse($this->subject->isInLibrary('some-mbid', null, 'Some Album'));
    }

    public function testIsInLibraryMatchesATitleSpelledWithOtherPunctuation(): void
    {
        $statement = $this->createMock(\PDOStatement::class);
        $statement->method('fetchColumn')->willReturnOnConsecutiveCalls('Some Other Album', "Don't Stop (Live)", false);

        $this->connection->method('fetchOne')->willReturn(false);
        $this->connection->expects(static::once())->method('query')->willReturn($statement);

        static::assertTrue($this->subject->isInLibrary('some-mbid', 42, 'Dont Stop Live'));
    }

    public function testMigrateArtistMigrates(): void
    {
        $oldObjectId = 666;
        $newObjectId = 42;

        $this->connection->expects(static::once())
            ->method('query')
            ->with(
                'UPDATE `wanted` SET `artist` = ? WHERE `artist` = ?',
                [
                    $newObjectId,
                    $oldObjectId
                ]
            );

        $this->subject->migrateArtist($oldObjectId, $newObjectId);
    }

    public function testPrototypeReturnsNewInstance(): void
    {
        self::assertInstanceOf(
            Wanted::class,
            $this->subject->prototype()
        );
    }

    public function testResolveArtistsFillsTheArtistFromItsMusicBrainzId(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->method('rowCount')->willReturn(3);

        $this->connection->expects(static::once())
            ->method('query')
            ->with(static::stringContains('`artist`.`mbid` = `wanted`.`artist_mbid`'))
            ->willReturn($statement);

        static::assertSame(3, $this->subject->resolveArtists());
    }

    protected function setUp(): void
    {
        $this->connection = $this->createMock(DatabaseConnectionInterface::class);
        $this->logger     = $this->createMock(LoggerInterface::class);

        $this->subject = new WantedRepository(
            $this->connection,
            $this->logger,
        );
    }
}

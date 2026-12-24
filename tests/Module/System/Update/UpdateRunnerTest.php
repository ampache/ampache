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

namespace Ampache\Module\System\Update;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Database\DatabaseConnectionInterface;
use Ampache\Module\Database\Exception\QueryFailedException;
use Ampache\Module\System\LegacyLogger;
use Ampache\Module\System\Update\Exception\UpdateFailedException;
use Ampache\Module\System\Update\Migration\MigrationInterface;
use Ampache\Repository\UpdateInfoRepositoryInterface;
use ArrayIterator;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use SEEC\PhpUnit\Helper\ConsecutiveParams;

class UpdateRunnerTest extends TestCase
{
    use ConsecutiveParams;

    private ConfigContainerInterface&MockObject $configContainer;
    private DatabaseConnectionInterface&MockObject $connection;
    private LoggerInterface&MockObject $logger;
    private UpdateRunner $subject;
    private UpdateInfoRepositoryInterface&MockObject $updateInfoRepository;

    public function testRunColumnCheckAddsAMissingColumnWhenAsked(): void
    {
        $migration = $this->createMock(MigrationInterface::class);
        $migration->method('getSchemaMigrations')->willReturn(new ArrayIterator(['column song.file_sort' => 'some-sql']));

        $this->connection->expects(static::exactly(2))
            ->method('query')
            ->willReturnCallback(function (string $sql): PDOStatement {
                if ($sql === 'SELECT `file_sort` FROM `song` LIMIT 0') {
                    throw new QueryFailedException();
                }

                self::assertSame('some-sql', $sql);

                return $this->createMock(PDOStatement::class);
            });

        self::assertSame('column song.file_sort', $this->subject->runSchemaCheck(new ArrayIterator([['migration' => $migration]]), true, 851002)->current());
    }

    public function testRunColumnCheckReportsAMissingColumnWithoutAddingIt(): void
    {
        $migration = $this->createMock(MigrationInterface::class);
        $migration->method('getSchemaMigrations')->willReturn(new ArrayIterator(['column song.file_sort' => 'some-sql']));

        $this->connection->expects(static::once())
            ->method('query')
            ->with('SELECT `file_sort` FROM `song` LIMIT 0')
            ->willThrowException(new QueryFailedException());

        self::assertSame('column song.file_sort', $this->subject->runSchemaCheck(new ArrayIterator([['migration' => $migration]]), false, 851002)->current());
    }

    public function testRunColumnCheckSkipsAColumnThatExists(): void
    {
        $migration = $this->createMock(MigrationInterface::class);
        $migration->method('getSchemaMigrations')->willReturn(new ArrayIterator(['column song.file_sort' => 'some-sql']));

        $this->connection->expects(static::once())
            ->method('query')
            ->with('SELECT `file_sort` FROM `song` LIMIT 0');

        self::assertNull($this->subject->runSchemaCheck(new ArrayIterator([['migration' => $migration]]), true, 851002)->current());
    }

    public function testRunKeepsTheCauseOfAFailedMigration(): void
    {
        $cause     = new QueryFailedException('Duplicate column name');
        $migration = $this->createMock(MigrationInterface::class);
        $migration->method('migrate')->willThrowException($cause);

        try {
            $this->subject->run(new ArrayIterator([['versionFormatted' => '8.6.0', 'version' => 860001, 'migration' => $migration]]));
            self::fail('UpdateFailedException expected');
        } catch (UpdateFailedException $error) {
            self::assertSame('Duplicate column name', $error->getMessage());
            self::assertSame($cause, $error->getPrevious());
        }
    }

    public function testRunSchemaCheckLooksUpAnIndexInTheInformationSchema(): void
    {
        $migration = $this->createMock(MigrationInterface::class);
        $migration->method('getSchemaMigrations')->willReturn(new ArrayIterator(['index tag_map.tag_object_IDX' => 'some-sql']));

        $statement = $this->createMock(PDOStatement::class);
        $statement->method('fetchColumn')->willReturn(false);

        $this->connection->expects(static::once())
            ->method('query')
            ->with(static::stringContains('INDEX_NAME'), ['tag_map', 'tag_object_IDX'])
            ->willReturn($statement);

        self::assertSame('index tag_map.tag_object_IDX', $this->subject->runSchemaCheck(new ArrayIterator([['migration' => $migration]]), false, 851001)->current());
    }

    public function testRunSchemaCheckSkipsAnIndexThatExists(): void
    {
        $migration = $this->createMock(MigrationInterface::class);
        $migration->method('getSchemaMigrations')->willReturn(new ArrayIterator(['index tag_map.tag_object_IDX' => 'some-sql']));

        $statement = $this->createMock(PDOStatement::class);
        $statement->method('fetchColumn')->willReturn('1');

        $this->connection->expects(static::once())->method('query')->willReturn($statement);

        self::assertNull($this->subject->runSchemaCheck(new ArrayIterator([['migration' => $migration]]), true, 851001)->current());
    }

    public function testRunTableCheckReturnsNullIfEverythingIsAlright(): void
    {
        $tableName = 'some-table';
        $sql       = 'some-sql';

        $migration = $this->createMock(MigrationInterface::class);
        $updates   = new ArrayIterator([[
            'migration' => $migration,
        ]]);

        $migration->expects(static::once())
            ->method('getTableMigrations')
            ->with('utf8mb4_unicode_ci', 'utf8mb4', 'InnoDB')
            ->willReturn(new ArrayIterator([$tableName => $sql]));

        $this->connection->expects(static::once())
            ->method('query')
            ->with(sprintf('DESCRIBE `%s`', $tableName));

        self::assertNull(
            $this->subject->runTableCheck(
                $updates,
                true,
                600000
            )->current(),
        );
    }

    public function testRunTableCheckReturnsTableWithoutAction(): void
    {
        $tableName = 'some-table';
        $sql       = 'some-sql';

        $migration = $this->createMock(MigrationInterface::class);
        $updates   = new ArrayIterator([[
            'migration' => $migration,
        ]]);

        $migration->expects(static::once())
            ->method('getTableMigrations')
            ->with('utf8mb4_unicode_ci', 'utf8mb4', 'InnoDB')
            ->willReturn(new ArrayIterator([$tableName => $sql]));

        $this->connection->expects(static::once())
            ->method('query')
            ->with(sprintf('DESCRIBE `%s`', $tableName))
            ->willThrowException(new QueryFailedException());

        $this->logger->expects(static::once())
            ->method('warning')
            ->with(
                'Missing table: ' . $tableName,
                [
                    LegacyLogger::CONTEXT_TYPE => UpdateRunner::class
                ]
            );

        self::assertSame(
            $tableName,
            $this->subject->runTableCheck(
                $updates,
                false,
                600000
            )->current()
        );
    }

    protected function setUp(): void
    {
        $this->connection           = $this->createMock(DatabaseConnectionInterface::class);
        $this->logger               = $this->createMock(LoggerInterface::class);
        $this->updateInfoRepository = $this->createMock(UpdateInfoRepositoryInterface::class);
        $this->configContainer      = $this->createMock(ConfigContainerInterface::class);

        $this->subject = new UpdateRunner(
            $this->connection,
            $this->logger,
            $this->updateInfoRepository,
            $this->configContainer
        );
    }
}

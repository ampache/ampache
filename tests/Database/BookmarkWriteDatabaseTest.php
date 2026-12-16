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
use Ampache\Repository\BookmarkRepository;
use Ampache\Repository\BookmarkRepositoryInterface;
use Ampache\Repository\Model\Bookmark;
use Override;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * A created bookmark is the one returned, and an edit without a comment keeps the stored one.
 */
class BookmarkWriteDatabaseTest extends DatabaseTestCase
{
    private mixed $previousDic = null;
    private BookmarkRepository $repository;

    public function testCreateReturnsTheIdOfTheRowItInserted(): void
    {
        $newer = $this->repository->create(7, 10, 'a', 'song', 1, 2000, false);
        $older = Bookmark::create(['position' => 20, 'comment' => '', 'object_type' => 'song', 'object_id' => 1], 7, 1000);

        self::assertNotSame($newer, $older);
        self::assertSame(20, (int) $this->value('SELECT `position` FROM `bookmark` WHERE `id` = ' . $older));
        // the newest match is the other row, which is what reloading by date used to hand back
        self::assertSame([$newer, $older], $this->repository->findIdsByObject(7, 'song', 1, null));
    }

    public function testEditWithACommentReplacesIt(): void
    {
        $id = $this->repository->create(7, 10, 'my client', 'song', 1, 1000, false);

        Bookmark::edit($id, ['position' => 55, 'comment' => 'other'], 3000);

        self::assertSame('other', $this->value('SELECT `comment` FROM `bookmark` WHERE `id` = ' . $id));
    }

    public function testEditWithoutACommentKeepsTheStoredComment(): void
    {
        $id = $this->repository->create(7, 10, 'my client', 'song', 1, 1000, false);

        Bookmark::edit($id, ['position' => 55, 'comment' => null], 3000);

        self::assertSame('my client', $this->value('SELECT `comment` FROM `bookmark` WHERE `id` = ' . $id));
        self::assertSame(55, (int) $this->value('SELECT `position` FROM `bookmark` WHERE `id` = ' . $id));
        self::assertSame(3000, (int) $this->value('SELECT `update_date` FROM `bookmark` WHERE `id` = ' . $id));
    }

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = new BookmarkRepository(new DbaDatabaseConnection(), new NullLogger());

        $dic = $this->createMock(ContainerInterface::class);
        $dic->method('get')->willReturnCallback(fn(string $id): mixed => ($id === BookmarkRepositoryInterface::class) ? $this->repository : new NullLogger());
        $this->previousDic = $GLOBALS['dic'] ?? null;
        $GLOBALS['dic']    = $dic;
    }

    #[Override]
    protected function tearDown(): void
    {
        $GLOBALS['dic'] = $this->previousDic;

        parent::tearDown();
    }

    private function value(string $sql): string
    {
        return (string) self::$pdo->query($sql)->fetchColumn();
    }
}

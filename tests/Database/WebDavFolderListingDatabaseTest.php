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
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Repository\FolderRepository;
use Mockery;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * WebDAV lists a folder through `FolderRepository::getChildren()`, so a disabled song there is shown only to
 * the managers who may still download it.
 */
class WebDavFolderListingDatabaseTest extends DatabaseTestCase
{
    private int $disabledSong;
    private int $enabledSong;
    private bool $manager = false;
    private mixed $previousDic;
    private int $subFolder;

    public function testAManagerSeesADisabledSong(): void
    {
        $this->manager = true;

        self::assertSame(
            [['song', $this->disabledSong], ['song', $this->enabledSong], ['folder', $this->subFolder]],
            $this->children()
        );
    }

    public function testAUserDoesNotSeeADisabledSong(): void
    {
        self::assertSame(
            [['song', $this->enabledSong], ['folder', $this->subFolder]],
            $this->children()
        );
    }

    protected function setUp(): void
    {
        $privileges = Mockery::mock(PrivilegeCheckerInterface::class);
        $privileges->shouldReceive('check')->andReturnUsing(fn(): bool => $this->manager);
        $dic = Mockery::mock(ContainerInterface::class);
        $dic->shouldReceive('get')->andReturnUsing(
            static fn(string $id): object => ($id === PrivilegeCheckerInterface::class) ? $privileges : new NullLogger()
        );

        $this->previousDic = $GLOBALS['dic'] ?? null;
        $GLOBALS['dic']    = $dic;

        self::$pdo->exec('DELETE FROM `song`; DELETE FROM `folder_map`;');
        $this->enabledSong  = self::insert('song', ['file' => '/music/b.mp3', 'catalog' => 1, 'enabled' => 1]);
        $this->disabledSong = self::insert('song', ['file' => '/music/a.mp3', 'catalog' => 1, 'enabled' => 0]);
        $this->subFolder    = 8;
        self::insert('folder_map', ['folder_id' => 5, 'object_id' => $this->disabledSong, 'object_type' => 'song', 'name' => 'a.mp3', 'catalog' => 1]);
        self::insert('folder_map', ['folder_id' => 5, 'object_id' => $this->enabledSong, 'object_type' => 'song', 'name' => 'b.mp3', 'catalog' => 1]);
        self::insert('folder_map', ['folder_id' => 5, 'object_id' => $this->subFolder, 'object_type' => 'folder', 'name' => 'c', 'catalog' => 1]);
    }

    protected function tearDown(): void
    {
        $GLOBALS['dic'] = $this->previousDic;
        Mockery::close();
    }

    /**
     * @return list<array{string, int}>
     */
    private function children(): array
    {
        $repository = new FolderRepository(new DbaDatabaseConnection(), new NullLogger());

        return array_map(
            static fn(array $row): array => [$row['object_type']->value, $row['object_id']],
            array_values($repository->getChildren(5, 2))
        );
    }
}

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

use Ampache\Config\AmpConfig;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Repository\CollectionRepository;
use Ampache\Repository\FolderRepository;
use Psr\Log\NullLogger;

/**
 * Lists of mixed items leave out the disabled ones for anyone below a manager.
 */
class HiddenItemListDatabaseTest extends SongLibraryDatabaseTestCase
{
    private const int USER = 5;

    public function testACollectionLeavesOutADisabledSong(): void
    {
        [$enabled, $disabled] = $this->enabledAndDisabledSong();
        $collection           = self::insert('collection', ['name' => 'Mine', 'user' => self::USER, 'type' => 'public']);
        foreach ([$enabled, $disabled] as $track => $song) {
            self::insert('collection_map', ['collection' => $collection, 'object_id' => $song, 'object_type' => 'song', 'track' => $track + 1]);
        }

        $repository = new CollectionRepository(new DbaDatabaseConnection(), new NullLogger());

        $this->signInAs(AccessLevelEnum::USER);
        self::assertSame([$enabled], array_column($repository->getItems($collection, self::USER), 'object_id'));

        $this->signInAs(AccessLevelEnum::MANAGER);
        self::assertSame([$enabled, $disabled], array_column($repository->getItems($collection, self::USER), 'object_id'));
    }

    public function testAFolderListingLeavesOutADisabledSong(): void
    {
        [$enabled, $disabled] = $this->enabledAndDisabledSong();
        $folder               = self::insert('folder', ['name' => 'Music', 'catalog' => 1, 'path_name' => '/tmp/music']);
        foreach ([$enabled, $disabled] as $song) {
            self::insert('folder_map', ['folder_id' => $folder, 'object_id' => $song, 'object_type' => 'song', 'name' => 'song' . $song, 'catalog' => 1, 'path_name' => '/tmp/music/' . $song]);
        }

        $repository = new FolderRepository(new DbaDatabaseConnection(), new NullLogger());

        $this->signInAs(AccessLevelEnum::USER);
        self::assertSame([$enabled], array_column($repository->getObjects($folder, self::USER), 'object_id'));
    }

    protected function setUp(): void
    {
        parent::setUp();

        AmpConfig::set('catalog_filter', false, true);
        self::$pdo->exec('DELETE FROM `collection`; DELETE FROM `collection_map`; DELETE FROM `folder`; DELETE FROM `folder_map`;');
    }

    /**
     * @return array{int, int}
     */
    private function enabledAndDisabledSong(): array
    {
        $artist   = self::insert('artist', ['name' => 'Band']);
        $album    = $this->album('Listed', $artist);
        $disk     = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => 1]);
        $enabled  = $this->song($artist, $album, $disk);
        $disabled = $this->song($artist, $album, $disk);
        self::$pdo->exec('UPDATE `song` SET `enabled` = 0 WHERE `id` = ' . $disabled);

        return [$enabled, $disabled];
    }

    private function signInAs(AccessLevelEnum $level): void
    {
        $privileges = $this->createStub(PrivilegeCheckerInterface::class);
        $privileges->method('check')->willReturnCallback(
            static fn(AccessTypeEnum $type, AccessLevelEnum $asked, ?int $userId = null): bool => $asked->value <= $level->value
        );
        $this->provide(PrivilegeCheckerInterface::class, $privileges);
    }
}

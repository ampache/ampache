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

namespace Ampache\Module\Application;

use Ampache\Config\AmpConfig;
use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Album\Deletion\AlbumDeleterInterface;
use Ampache\Module\Album\Deletion\AlbumDiskDeleterInterface;
use Ampache\Module\Application\Album\ConfirmDeleteAction as AlbumConfirmDeleteAction;
use Ampache\Module\Application\Album\ConfirmDeleteDiskAction;
use Ampache\Module\Application\Artist\ConfirmDeleteAction as ArtistConfirmDeleteAction;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Application\Song\ConfirmDeleteAction as SongConfirmDeleteAction;
use Ampache\Module\Artist\Deletion\ArtistDeleterInterface;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Song\Deletion\SongDeleterInterface;
use Ampache\Module\Util\DeletionUrlResolverInterface;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\AlbumDisk;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Deleting an upload from disk: managers always may, its owner only while upload_allow_remove is on, and nobody
 * while delete_from_disk is off.
 */
class UploadAllowRemoveTest extends TestCase
{
    private const int SOMEONE_ELSE = 7;
    private const int VIEWER       = 42;

    private mixed $previousDic;
    private mixed $previousUser;

    /**
     * @return iterable<string, array{string, AccessLevelEnum, bool, bool, bool, bool}>
     */
    public static function provideDeletions(): iterable
    {
        foreach (['song', 'album', 'album disk', 'artist'] as $type) {
            yield "$type, its owner, upload_allow_remove on" => [$type, AccessLevelEnum::USER, true, true, true, true];
            yield "$type, its owner, upload_allow_remove off" => [$type, AccessLevelEnum::USER, true, false, true, false];
            yield "$type, another user, upload_allow_remove on" => [$type, AccessLevelEnum::USER, false, true, true, false];
            yield "$type, a content manager who is not the owner" => [$type, AccessLevelEnum::CONTENT_MANAGER, false, true, true, false];
            yield "$type, a manager, upload_allow_remove off" => [$type, AccessLevelEnum::MANAGER, false, false, true, true];
            yield "$type, its owner, delete_from_disk off" => [$type, AccessLevelEnum::USER, true, true, false, false];
            yield "$type, an admin, delete_from_disk off" => [$type, AccessLevelEnum::ADMIN, false, true, false, false];
        }
    }

    public function testAnApiUserIsJudgedByTheIdTheApiHandsOver(): void
    {
        $this->arrange(AccessLevelEnum::USER, true, true);
        unset($GLOBALS['user']);

        $song = $this->createStub(Song::class);
        $song->method('get_user_owner')->willReturn(self::VIEWER);

        self::assertTrue(Catalog::can_remove($song, self::VIEWER));
        self::assertFalse(Catalog::can_remove($song, self::SOMEONE_ELSE));
    }

    public function testNobodySignedInRemovesNothing(): void
    {
        $this->arrange(AccessLevelEnum::ADMIN, true, true);
        unset($GLOBALS['user']);

        $song = $this->createStub(Song::class);
        $song->method('get_user_owner')->willReturn(null);

        self::assertFalse(Catalog::can_remove($song));
    }

    #[DataProvider('provideDeletions')]
    public function testOnlyAManagerOrTheOwnerWithUploadAllowRemoveDeletesFromDisk(
        string $type,
        AccessLevelEnum $role,
        bool $owner,
        bool $uploadAllowRemove,
        bool $deleteFromDisk,
        bool $expected,
    ): void {
        $this->arrange($role, $uploadAllowRemove, $deleteFromDisk);

        $ownerId = ($owner) ? self::VIEWER : self::SOMEONE_ELSE;
        $deleted = false;
        $record  = static function () use (&$deleted): void {
            $deleted = true;
        };

        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('verifyForm')->willReturn(true);
        $requestParser->method('getFromRequest')->willReturn('666');

        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method('createAlbum')->willReturn($this->createItem(Album::class, $ownerId));
        $modelFactory->method('createAlbumDisk')->willReturn($this->createItem(AlbumDisk::class, $ownerId));
        $modelFactory->method('createArtist')->willReturn($this->createItem(Artist::class, $ownerId));
        $modelFactory->method('createSong')->willReturn($this->createItem(Song::class, $ownerId));

        $songDeleter = $this->createStub(SongDeleterInterface::class);
        $songDeleter->method('delete')->willReturnCallback(static function () use ($record): bool {
            $record();

            return true;
        });
        $albumDeleter = $this->createStub(AlbumDeleterInterface::class);
        $albumDeleter->method('delete')->willReturnCallback($record);
        $albumDiskDeleter = $this->createStub(AlbumDiskDeleterInterface::class);
        $albumDiskDeleter->method('delete')->willReturnCallback(static function () use ($record): bool {
            $record();

            return false;
        });
        $artistDeleter = $this->createStub(ArtistDeleterInterface::class);
        $artistDeleter->method('remove')->willReturnCallback($record);

        $shared = [
            'requestParser' => $requestParser,
            'configContainer' => $this->createStub(ConfigContainerInterface::class),
            'ui' => $this->createStub(UiInterface::class),
            'modelFactory' => $modelFactory,
            'deletionUrlResolver' => $this->createStub(DeletionUrlResolverInterface::class),
        ];
        $action = match ($type) {
            'song' => new SongConfirmDeleteAction(...$shared, songDeleter: $songDeleter),
            'album' => new AlbumConfirmDeleteAction(...$shared, albumDeleter: $albumDeleter),
            'album disk' => new ConfirmDeleteDiskAction(...$shared, albumDiskDeleter: $albumDiskDeleter),
            default => new ArtistConfirmDeleteAction(...$shared, artistDeleter: $artistDeleter),
        };

        $refused = false;
        try {
            $action->run($this->createStub(ServerRequestInterface::class), $this->createStub(GuiGatekeeperInterface::class));
        } catch (AccessDeniedException) {
            $refused = true;
        }

        self::assertSame($expected, $deleted);
        self::assertSame(!$expected, $refused);
    }

    protected function setUp(): void
    {
        $this->previousDic  = $GLOBALS['dic'] ?? null;
        $this->previousUser = $GLOBALS['user'] ?? null;
    }

    protected function tearDown(): void
    {
        $GLOBALS['dic']  = $this->previousDic;
        $GLOBALS['user'] = $this->previousUser;

        AmpConfig::set('upload_allow_remove', false, true);
        AmpConfig::set('delete_from_disk', false, true);
    }

    private function arrange(AccessLevelEnum $role, bool $uploadAllowRemove, bool $deleteFromDisk): void
    {
        AmpConfig::set('upload_allow_remove', $uploadAllowRemove, true);
        AmpConfig::set('delete_from_disk', $deleteFromDisk, true);

        $user     = $this->createStub(User::class);
        $user->id = self::VIEWER;
        $user->method('getId')->willReturn(self::VIEWER);

        $privilegeChecker = $this->createStub(PrivilegeCheckerInterface::class);
        $privilegeChecker->method('check')->willReturnCallback(
            static fn(AccessTypeEnum $type, AccessLevelEnum $level): bool => $role->value >= $level->value
        );

        $dic = $this->createStub(ContainerInterface::class);
        $dic->method('get')->willReturn($privilegeChecker);

        $GLOBALS['dic']  = $dic;
        $GLOBALS['user'] = $user;
    }

    /**
     * @template T of Album|AlbumDisk|Artist|Song
     * @param class-string<T> $className
     * @return T
     */
    private function createItem(string $className, int $ownerId): Album|AlbumDisk|Artist|Song
    {
        $item = $this->createStub($className);
        $item->method('get_user_owner')->willReturn($ownerId);

        return $item;
    }
}

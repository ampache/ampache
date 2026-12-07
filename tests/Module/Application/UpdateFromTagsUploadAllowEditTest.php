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

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\Application\Album\UpdateDiskFromTagsAction;
use Ampache\Module\Application\Album\UpdateFromTagsAction as AlbumUpdateFromTagsAction;
use Ampache\Module\Application\Artist\UpdateFromTagsAction as ArtistUpdateFromTagsAction;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Application\Exception\ObjectNotFoundException;
use Ampache\Module\Application\Song\UpdateFromTagsAction as SongUpdateFromTagsAction;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Catalog\SingleItemUpdaterInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\AlbumDisk;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Song;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

/**
 * With upload_allow_edit off, the owner of an upload may no more rewrite it from its tags than edit it by hand.
 */
class UpdateFromTagsUploadAllowEditTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string<ApplicationActionInterface>, string, class-string, string}>
     */
    public static function provideActions(): iterable
    {
        yield 'song' => [SongUpdateFromTagsAction::class, 'song_id', Song::class, 'createSong'];
        yield 'album' => [AlbumUpdateFromTagsAction::class, 'album_id', Album::class, 'createAlbum'];
        yield 'album disk' => [UpdateDiskFromTagsAction::class, 'album_disk', AlbumDisk::class, 'createAlbumDisk'];
        yield 'artist' => [ArtistUpdateFromTagsAction::class, 'artist', Artist::class, 'createArtist'];
    }

    /**
     * @return iterable<string, array{class-string<ApplicationActionInterface>, string, class-string, string, bool, bool, bool, bool}>
     */
    public static function provideActionsAndRoles(): iterable
    {
        foreach (self::provideActions() as $name => $action) {
            yield "$name, its owner, upload_allow_edit on" => [...$action, false, true, true, true];
            yield "$name, another user, upload_allow_edit on" => [...$action, false, false, true, false];
            yield "$name, another user, upload_allow_edit off" => [...$action, false, false, false, false];
            yield "$name, a content manager who is not the owner, upload_allow_edit off" => [...$action, true, false, false, true];
        }
    }

    /**
     * @param class-string<ApplicationActionInterface> $actionClass
     * @param class-string $itemClass
     */
    #[DataProvider('provideActions')]
    public function testAnItemThatIsGoneIsNotFoundBeforeAnyRightIsRead(string $actionClass, string $queryKey, string $itemClass, string $factoryMethod): void
    {
        $item = $this->createStub($itemClass);
        $item->method('isNew')->willReturn(true);

        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method($factoryMethod)->willReturn($item);

        $singleItemUpdater = $this->createMock(SingleItemUpdaterInterface::class);
        $singleItemUpdater->expects(self::never())->method('update');

        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn([$queryKey => '666']);

        $gatekeeper = $this->createStub(GuiGatekeeperInterface::class);
        $gatekeeper->method('mayAccess')->willReturn(true);

        $this->expectException(ObjectNotFoundException::class);

        new $actionClass(
            modelFactory: $modelFactory,
            ui: $this->createStub(UiInterface::class),
            configContainer: $this->createStub(ConfigContainerInterface::class),
            singleItemUpdater: $singleItemUpdater,
        )->run($request, $gatekeeper);
    }

    /**
     * @param class-string<ApplicationActionInterface> $actionClass
     * @param class-string $itemClass
     */
    #[DataProvider('provideActionsAndRoles')]
    public function testOnlyAContentManagerOrTheOwnerWithUploadAllowEditRewritesFromTags(
        string $actionClass,
        string $queryKey,
        string $itemClass,
        string $factoryMethod,
        bool $contentManager,
        bool $owner,
        bool $uploadAllowEdit,
        bool $expected,
    ): void {
        $item = $this->createStub($itemClass);
        $item->method('isNew')->willReturn(false);
        $item->method('get_user_owner')->willReturn(($owner) ? 24 : 7);

        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method($factoryMethod)->willReturn($item);

        $configContainer = $this->createStub(ConfigContainerInterface::class);
        $configContainer->method('isFeatureEnabled')->willReturnCallback(
            static fn(string $key): bool => $key === ConfigurationKeyEnum::UPLOAD_ALLOW_EDIT && $uploadAllowEdit
        );

        $updated           = false;
        $singleItemUpdater = $this->createStub(SingleItemUpdaterInterface::class);
        $singleItemUpdater->method('update')->willReturnCallback(static function () use (&$updated): string {
            $updated = true;

            return 'some-url';
        });

        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn([$queryKey => '666']);

        $gatekeeper = $this->createStub(GuiGatekeeperInterface::class);
        $gatekeeper->method('mayAccess')->willReturn($contentManager);
        $gatekeeper->method('getUserId')->willReturn(24);

        $refused = false;
        ob_start();

        try {
            new $actionClass(
                modelFactory: $modelFactory,
                ui: $this->createStub(UiInterface::class),
                configContainer: $configContainer,
                singleItemUpdater: $singleItemUpdater,
            )->run($request, $gatekeeper);
        } catch (AccessDeniedException) {
            $refused = true;
        } finally {
            ob_end_clean();
        }

        self::assertSame($expected, $updated);
        self::assertSame(!$expected, $refused);
    }

    /**
     * @param class-string<ApplicationActionInterface> $actionClass
     * @param class-string $itemClass
     */
    #[DataProvider('provideActions')]
    public function testTheOwnerIsRefusedWhenUploadAllowEditIsOff(string $actionClass, string $queryKey, string $itemClass, string $factoryMethod): void
    {
        $item = $this->createStub($itemClass);
        $item->method('isNew')->willReturn(false);
        $item->method('get_user_owner')->willReturn(24);

        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method($factoryMethod)->willReturn($item);

        $configContainer = $this->createStub(ConfigContainerInterface::class);
        $configContainer->method('isFeatureEnabled')->willReturnCallback(
            static fn(string $key): bool => $key !== ConfigurationKeyEnum::UPLOAD_ALLOW_EDIT
        );

        $singleItemUpdater = $this->createMock(SingleItemUpdaterInterface::class);
        $singleItemUpdater->expects(self::never())->method('update');

        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn([$queryKey => '666']);

        // the owner, who is not a content manager
        $gatekeeper = $this->createStub(GuiGatekeeperInterface::class);
        $gatekeeper->method('mayAccess')->willReturn(false);
        $gatekeeper->method('getUserId')->willReturn(24);

        $this->expectException(AccessDeniedException::class);

        new $actionClass(
            modelFactory: $modelFactory,
            ui: $this->createStub(UiInterface::class),
            configContainer: $configContainer,
            singleItemUpdater: $singleItemUpdater,
        )->run($request, $gatekeeper);
    }
}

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

namespace Ampache\Module\Application\Share;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\User\PasswordGeneratorInterface;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Module\Util\ZipHandlerInterface;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\User;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

class ShowCreateActionTest extends TestCase
{
    // the form would name another user's private playlist, which share.php shows to anyone who asks
    public function testTheFormIsNotShownForAnotherUsersPrivatePlaylist(): void
    {
        $configContainer = $this->createStub(ConfigContainerInterface::class);
        $configContainer->method('isFeatureEnabled')
            ->willReturn(true);

        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('getFromRequest')
            ->willReturnMap([['type', 'playlist'], ['id', '7']]);

        $viewer   = $this->createStub(User::class);
        $playlist = $this->createMock(Playlist::class);
        $playlist->method('isNew')->willReturn(false);
        $playlist->expects(static::once())->method('isVisible')->with($viewer)->willReturn(false);

        $libraryItemLoader = $this->createStub(LibraryItemLoaderInterface::class);
        $libraryItemLoader->method('load')->willReturn($playlist);
        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method('createPlaylist')->willReturn($playlist);
        $gatekeeper = $this->createStub(GuiGatekeeperInterface::class);
        $gatekeeper->method('getUser')->willReturn($viewer);

        $this->expectOutputString('');

        new ShowCreateAction(
            $requestParser,
            $configContainer,
            $this->createStub(UiInterface::class),
            $this->createStub(PasswordGeneratorInterface::class),
            $this->createStub(ZipHandlerInterface::class),
            $libraryItemLoader,
            $modelFactory,
        )->run($this->createStub(ServerRequestInterface::class), $gatekeeper);
    }

    // the artist page offers the advanced share, so its form loads an artist instead of staying empty
    public function testTheFormLoadsAnArtist(): void
    {
        $configContainer = $this->createStub(ConfigContainerInterface::class);
        $configContainer->method('isFeatureEnabled')
            ->willReturn(true);

        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('getFromRequest')
            ->willReturnMap([['type', 'artist'], ['id', '7']]);

        $libraryItemLoader = $this->createMock(LibraryItemLoaderInterface::class);
        $libraryItemLoader->expects(static::once())
            ->method('load')
            ->with(LibraryItemEnum::ARTIST, 7, self::containsEqual(Artist::class))
            ->willReturn(null);

        new ShowCreateAction(
            $requestParser,
            $configContainer,
            $this->createStub(UiInterface::class),
            $this->createStub(PasswordGeneratorInterface::class),
            $this->createStub(ZipHandlerInterface::class),
            $libraryItemLoader,
            $this->createStub(ModelFactoryInterface::class),
        )->run($this->createStub(ServerRequestInterface::class), $this->createStub(GuiGatekeeperInterface::class));
    }

    // an episode offers the advanced share too, so its form loads the episode instead of staying empty
    public function testTheFormLoadsAnEpisode(): void
    {
        $configContainer = $this->createStub(ConfigContainerInterface::class);
        $configContainer->method('isFeatureEnabled')
            ->willReturn(true);

        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('getFromRequest')
            ->willReturnMap([['type', 'podcast_episode'], ['id', '7']]);

        $libraryItemLoader = $this->createMock(LibraryItemLoaderInterface::class);
        $libraryItemLoader->expects(static::once())
            ->method('load')
            ->with(LibraryItemEnum::PODCAST_EPISODE, 7, self::containsEqual(Podcast_Episode::class))
            ->willReturn(null);

        new ShowCreateAction(
            $requestParser,
            $configContainer,
            $this->createStub(UiInterface::class),
            $this->createStub(PasswordGeneratorInterface::class),
            $this->createStub(ZipHandlerInterface::class),
            $libraryItemLoader,
            $this->createStub(ModelFactoryInterface::class),
        )->run($this->createStub(ServerRequestInterface::class), $this->createStub(GuiGatekeeperInterface::class));
    }
}

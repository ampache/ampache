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

namespace Ampache\Module\Application\Stream;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Database\Query\Browse;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Playback\LowRatedSongFilterInterface;
use Ampache\Module\Statistics\Stats;
use Ampache\Module\User\Activity\UserActivityPosterInterface;
use Ampache\Repository\AlbumRepositoryInterface;
use Ampache\Repository\ArtistRepositoryInterface;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\User;
use Ampache\Repository\PodcastEpisodeRepositoryInterface;
use Ampache\Repository\PodcastRepositoryInterface;
use Ampache\Repository\SongRepositoryInterface;
use Ampache\Repository\UserActivityRepositoryInterface;
use Ampache\Repository\VideoRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

class PlayItemActionTest extends TestCase
{
    // a search's play buttons name its browse: its medias play as they come, minus an album's low rated songs
    public function testABrowsePlaysItsMedias(): void
    {
        $_REQUEST['object_type'] = 'browse';
        $_GET['object_id']       = '7';

        $medias = [['object_type' => LibraryItemEnum::SONG, 'object_id' => 12]];
        $browse = $this->createMock(Browse::class);
        $browse->method('get_type')->willReturn('album');
        $browse->expects(self::once())
            ->method('get_medias')
            ->willReturn($medias);

        // the filter keeps nothing so the action stops short of the stream, which needs a database
        $filter = $this->createMock(LowRatedSongFilterInterface::class);
        $filter->method('thresholdFrom')->willReturn(2);
        $filter->expects(self::once())
            ->method('filter')
            ->with($medias, 0, 2)
            ->willReturn([]);

        $browseFactory = $this->createMock(BrowseFactoryInterface::class);
        $browseFactory->expects(self::once())
            ->method('create')
            ->with(7)
            ->willReturn($browse);

        $loader = $this->createMock(LibraryItemLoaderInterface::class);
        $loader->expects(self::never())
            ->method('load');

        $this->play($loader, $browseFactory, $filter);
    }

    // a playlist id is a plain request value, so expanding a private one streams someone else's list
    public function testAPrivatePlaylistIsNotExpanded(): void
    {
        $playlist = $this->playlist(false);

        $playlist->expects(self::never())
            ->method('get_medias');

        $this->stream($playlist);
    }

    public function testAVisiblePlaylistIsExpanded(): void
    {
        $playlist = $this->playlist(true);

        $playlist->expects(self::once())
            ->method('get_medias')
            ->willReturn([]);

        $this->stream($playlist);
    }

    protected function tearDown(): void
    {
        unset($_REQUEST['object_type'], $_GET['object_id']);
    }

    private function play(
        LibraryItemLoaderInterface $loader,
        BrowseFactoryInterface $browseFactory,
        LowRatedSongFilterInterface $filter,
    ): void {
        $config = $this->createMock(ConfigContainerInterface::class);
        $config->method('get')->willReturn('');

        $subject = new PlayItemAction(
            $this->createMock(LoggerInterface::class),
            $config,
            $loader,
            new Stats(
                $this->createMock(AlbumRepositoryInterface::class),
                $this->createMock(ArtistRepositoryInterface::class),
                $this->createMock(PodcastEpisodeRepositoryInterface::class),
                $this->createMock(PodcastRepositoryInterface::class),
                $this->createMock(SongRepositoryInterface::class),
                $this->createMock(UserActivityPosterInterface::class),
                $this->createMock(UserActivityRepositoryInterface::class),
                $this->createMock(VideoRepositoryInterface::class),
                $this->createMock(LoggerInterface::class),
            ),
            $browseFactory,
            $filter,
        );

        $gatekeeper = $this->createMock(GuiGatekeeperInterface::class);
        $gatekeeper->method('getUser')->willReturn($this->createMock(User::class));

        self::assertNull($subject->run($this->createMock(ServerRequestInterface::class), $gatekeeper));
    }

    private function playlist(bool $visible): Playlist
    {
        $playlist = $this->createMock(Playlist::class);
        $playlist->method('isVisible')->willReturn($visible);

        return $playlist;
    }

    private function stream(Playlist $playlist): void
    {
        $_REQUEST['object_type'] = 'playlist';
        $_GET['object_id']       = '42';

        $loader = $this->createMock(LibraryItemLoaderInterface::class);
        $loader->method('load')
            ->with(LibraryItemEnum::PLAYLIST, 42)
            ->willReturn($playlist);

        $this->play(
            $loader,
            $this->createMock(BrowseFactoryInterface::class),
            $this->createMock(LowRatedSongFilterInterface::class),
        );
    }
}

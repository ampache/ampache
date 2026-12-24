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

namespace Ampache\Module\Util\Rss;

use Ampache\Module\Shout\ShoutObjectLoaderInterface;
use Ampache\Module\Statistics\StatsListBuilderInterface;
use Ampache\Module\Util\Rss\Type\FeedTypeInterface;
use Ampache\Module\Util\Rss\Type\LatestAlbumFeed;
use Ampache\Module\Util\Rss\Type\LatestArtistFeed;
use Ampache\Module\Util\Rss\Type\LatestShoutFeed;
use Ampache\Module\Util\Rss\Type\LatestSongFeed;
use Ampache\Module\Util\Rss\Type\LibraryItemFeed;
use Ampache\Module\Util\Rss\Type\NowPlayingFeed;
use Ampache\Module\Util\Rss\Type\RecentlyPlayedFeed;
use Ampache\Repository\Model\library_item;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\ShoutRepositoryInterface;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class RssFeedTypeFactory implements RssFeedTypeFactoryInterface
{
    public function __construct(
        private ContainerInterface $dic,
    ) {}

    /**
     * Creates a feed for recent albums
     */
    public function createLatestAlbumFeed(
        ?User $user,
        ServerRequestInterface $request,
    ): FeedTypeInterface {
        return new LatestAlbumFeed(
            $user,
            $request,
            $this->dic->get(StatsListBuilderInterface::class),
        );
    }

    /**
     * Creates a feed for recent artists
     */
    public function createLatestArtistFeed(
        ?User $user,
        ServerRequestInterface $request,
    ): FeedTypeInterface {
        return new LatestArtistFeed(
            $user,
            $request,
            $this->dic->get(StatsListBuilderInterface::class),
        );
    }

    /**
     * Creates a feed for recent shouts
     */
    public function createLatestShoutFeed(): FeedTypeInterface
    {
        return new LatestShoutFeed(
            $this->dic->get(ShoutRepositoryInterface::class),
            $this->dic->get(ShoutObjectLoaderInterface::class),
        );
    }

    /**
     * Creates a feed for recent songs
     */
    public function createLatestSongFeed(
        ?User $user,
        ServerRequestInterface $request,
    ): FeedTypeInterface {
        return new LatestSongFeed(
            $user,
            $request,
            $this->dic->get(StatsListBuilderInterface::class),
        );
    }

    /**
     * Creates the feed related to a certain library-item
     */
    public function createLibraryItemFeed(
        ?User $user,
        library_item $libraryItem,
    ): FeedTypeInterface {
        return new LibraryItemFeed(
            $this->dic->get(ModelFactoryInterface::class),
            $this->dic->get(LibraryItemLoaderInterface::class),
            $user,
            $libraryItem
        );
    }

    /**
     * Creates a feed for currently playing items
     */
    public function createNowPlayingFeed(): FeedTypeInterface
    {
        return new NowPlayingFeed();
    }

    /**
     * Creates a feed for recently played items
     */
    public function createRecentlyPlayedFeed(
        ?User $user,
    ): FeedTypeInterface {
        return new RecentlyPlayedFeed(
            $user,
            $this->dic->get(StatsListBuilderInterface::class)
        );
    }
}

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

namespace Ampache\Module\Application\Rss;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\Application\ApplicationActionInterface;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\System\LegacyLogger;
use Ampache\Module\Util\Rss\RssFeedTypeFactoryInterface;
use Ampache\Module\Util\Rss\Type\RssFeedTypeEnum;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\AlbumDisk;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\library_item;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\Podcast;
use Ampache\Repository\Model\ShownItemInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserRepositoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

final readonly class ShowAction implements ApplicationActionInterface
{
    public const string REQUEST_KEY = 'show';

    private const int CACHE_SECONDS = 300;

    private const int NOT_MODIFIED = 304;

    public function __construct(
        private ConfigContainerInterface $configContainer,
        private ResponseFactoryInterface $responseFactory,
        private UserRepositoryInterface $userRepository,
        private RssFeedTypeFactoryInterface $rssFeedTypeFactory,
        private LibraryItemLoaderInterface $libraryItemLoader,
        private LoggerInterface $logger,
    ) {}

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        /* Check Perms */
        if (
            $this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::USE_RSS) === false
            || $this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::DEMO_MODE)
        ) {
            // an empty body looks like a broken feed, so the log names the settings that produced it
            $this->logger->notice('RSS feeds are off, check use_rss and demo_mode', [LegacyLogger::CONTEXT_TYPE => self::class]);

            return null;
        }

        $queryParams = $request->getQueryParams();

        // a beautiful url spells the types with dashes
        $type     = RssFeedTypeEnum::tryFrom(str_replace('-', '_', (string) ($queryParams['type'] ?? ''))) ?? RssFeedTypeEnum::NOW_PLAYING;
        $rssToken = $queryParams['rsstoken'] ?? '';

        $user = $this->userRepository->getByRssToken($rssToken);
        if ($user instanceof User && $user->disabled) {
            // same as an unknown token: the feeds already take a null user
            $user = null;
        }

        if ($type === RssFeedTypeEnum::LIBRARY_ITEM) {
            $item = $this->libraryItemLoader->load(
                LibraryItemEnum::tryFrom(str_replace('-', '_', (string) ($queryParams['object_type'] ?? ''))) ?? LibraryItemEnum::SONG,
                (int) ($queryParams['object_id'] ?? 0),
                [Album::class, AlbumDisk::class, Artist::class, Podcast::class, Song::class]
            );

            // a feed link is public, so an item its reader cannot see has no feed
            if (!$item instanceof library_item || ($item instanceof ShownItemInterface && !$item->isShownTo($user))) {
                return null;
            }

            $handler = $this->rssFeedTypeFactory->createLibraryItemFeed($user, $item);
        } else {
            $handler = match ($type) {
                default => $this->rssFeedTypeFactory->createNowPlayingFeed(),
                RssFeedTypeEnum::RECENTLY_PLAYED => $this->rssFeedTypeFactory->createRecentlyPlayedFeed($user),
                RssFeedTypeEnum::LATEST_ALBUM => $this->rssFeedTypeFactory->createLatestAlbumFeed($user, $request),
                RssFeedTypeEnum::LATEST_ARTIST => $this->rssFeedTypeFactory->createLatestArtistFeed($user, $request),
                RssFeedTypeEnum::LATEST_SHOUT => $this->rssFeedTypeFactory->createLatestShoutFeed(),
                RssFeedTypeEnum::LATEST_SONG => $this->rssFeedTypeFactory->createLatestSongFeed($user, $request),
            };
        }

        $body = $handler->createView()->render();
        $etag = '"' . md5($body) . '"';

        $response = $this->responseFactory->createResponse()
            ->withHeader(
                'Content-Type',
                sprintf(
                    'application/xml; charset=%s',
                    $this->configContainer->get(ConfigurationKeyEnum::SITE_CHARSET)
                )
            )
            // bots and podcast apps poll feeds hard: let them cache, and answer 304 when nothing moved
            ->withHeader('ETag', $etag)
            ->withHeader('Cache-Control', 'public, max-age=' . self::CACHE_SECONDS);

        if ($this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::RSS_NOINDEX)) {
            $response = $response->withHeader('X-Robots-Tag', 'noindex');
        }

        // If-None-Match uses weak comparison, so a W/ prefix still matches
        $known = array_map(
            static fn(string $value): string => ltrim(trim($value), 'W/'),
            explode(',', $request->getHeaderLine('If-None-Match'))
        );
        if (in_array($etag, $known, true)) {
            return $response->withStatus(self::NOT_MODIFIED);
        }

        $response->getBody()->write($body);

        return $response;
    }
}

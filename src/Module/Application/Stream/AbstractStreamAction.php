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
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\Application\ApplicationActionInterface;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Application\Exception\ApplicationException;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Database\Query\Random;
use Ampache\Module\Playback\Democratic;
use Ampache\Module\Playback\Stream;
use Ampache\Module\Playback\Stream_Playlist;
use Ampache\Module\System\Core;
use Ampache\Module\System\LegacyLogger;
use Ampache\Module\System\Session;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

abstract class AbstractStreamAction implements ApplicationActionInterface
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ConfigContainerInterface $configContainer,
    ) {}

    /**
     * Refuses a user who may not stream these media, before any playlist is built.
     *
     * @param array<int, array{object_type: LibraryItemEnum, object_id: int, client?: string, player?: string, cache?: string, format?: string, transcode_to?: string}> $mediaIds
     *
     * @throws AccessDeniedException
     */
    protected function authorizeStream(array $mediaIds, string $streamType): void
    {
        if (!defined('NO_SESSION') && $streamType !== 'democratic' && !User::stream_control($mediaIds)) {
            $user = Core::get_global('user');
            $this->logger->warning(
                'Stream control failed for user ' . $user?->username,
                [LegacyLogger::CONTEXT_TYPE => self::class]
            );
            throw new AccessDeniedException();
        }
    }

    /**
     * @throws ApplicationException
     */
    protected function preCheck(
        GuiGatekeeperInterface $gatekeeper,
    ): bool {
        /* If we are running a demo, quit while you still can! */
        if (!defined('NO_SESSION') && ($this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::DEMO_MODE) || $this->configContainer->isAuthenticationEnabled() && $gatekeeper->mayAccess(
            AccessTypeEnum::INTERFACE,
            AccessLevelEnum::fromTextual(($this->configContainer->get('webplayer_level') ?? 'user'))
        ) === false)) {
            throw new AccessDeniedException();
        }

        return true;
    }

    /**
     * @throws ApplicationException
     *
     * @param array<int, array{object_type: LibraryItemEnum, object_id: int, client?: string, player?: string, cache?: string, format?: string, transcode_to?: string}> $mediaIds
     * @param list<string> $urls
     */
    protected function stream(
        array $mediaIds,
        array $urls,
        string $streamType = '',
        ?string $fileName = null,
        bool $preventCaching = false,
        bool $withWithdrawn = false,
    ): ?ResponseInterface {
        if ($streamType === 'stream') {
            $streamType = $this->configContainer->get(ConfigurationKeyEnum::PLAYLIST_TYPE);
        }

        $this->logger->debug(
            'Stream Type: ' . $streamType . ' Media IDs: ' . json_encode($mediaIds),
            [LegacyLogger::CONTEXT_TYPE => self::class]
        );
        if ($mediaIds !== [] || $urls !== []) {
            $this->authorizeStream($mediaIds, $streamType);
            $playlist = new Stream_Playlist();

            // don't do this if nothing is there
            if ($mediaIds !== []) {
                $this->logger->debug(
                    sprintf('Stream Type: %s Media Count: %d', $streamType, count($mediaIds)),
                    [LegacyLogger::CONTEXT_TYPE => self::class]
                );
                $playlist->add($mediaIds, '', null, $withWithdrawn);
            }

            if ($urls !== []) {
                $this->logger->debug(
                    sprintf('Stream Type: %s Loading URL: %s', $streamType, $urls[0]),
                    [LegacyLogger::CONTEXT_TYPE => self::class]
                );
                $playlist->add_urls($urls);
            }

            $this->streamPlaylist($playlist, $streamType, $fileName, $preventCaching);
        } else {
            $this->logger->debug(
                'No item. Ignoring...',
                [LegacyLogger::CONTEXT_TYPE => self::class]
            );
        }

        return null;
    }

    /**
     * Records the user on the stream session, then generates the playlist in the requested stream type.
     */
    protected function streamPlaylist(
        Stream_Playlist $playlist,
        string $streamType,
        ?string $fileName = null,
        bool $preventCaching = false,
    ): void {
        $user = Core::get_global('user');
        if ($user instanceof User && $user->getId() > -1) {
            Session::update_username(Stream::get_session(), (string) $user->username);
        }

        // Depending on the stream type, will either generate a redirect or actually do the streaming.
        $playlist->generate_playlist($streamType, false, $fileName, $preventCaching);
    }

    /**
     * Streams queue rows in order; a random or democratic row is a url, so media and urls are interleaved as queued.
     *
     * @param array<int, array{object_type: string, object_id: int, track_id: int, track: int, random_type: ?string}> $rows
     */
    protected function streamQueue(array $rows, string $streamType): ?ResponseInterface
    {
        if (array_all($rows, static fn(array $row): bool => $row['random_type'] === null && $row['object_type'] !== 'democratic')) {
            $media = [];
            foreach ($rows as $row) {
                $type = LibraryItemEnum::tryFrom($row['object_type']);
                if ($type !== null) {
                    $media[] = ['object_type' => $type, 'object_id' => $row['object_id']];
                }
            }

            return $this->stream($media, [], $streamType);
        }

        if ($streamType === 'stream') {
            $streamType = $this->configContainer->get(ConfigurationKeyEnum::PLAYLIST_TYPE);
        }

        $media = [];
        foreach ($rows as $row) {
            $type = LibraryItemEnum::tryFrom($row['object_type']);
            if ($row['random_type'] === null && $type !== null && $type !== LibraryItemEnum::DEMOCRATIC) {
                $media[] = ['object_type' => $type, 'object_id' => $row['object_id']];
            }
        }

        $this->authorizeStream($media, $streamType);

        $playlist = new Stream_Playlist();
        foreach ($rows as $row) {
            $type = LibraryItemEnum::tryFrom($row['object_type']);
            if ($row['random_type'] !== null) {
                $playlist->add_urls([Random::get_play_url($row['random_type'], $row['object_id'])]);
            } elseif ($type === LibraryItemEnum::DEMOCRATIC) {
                $playlist->add_urls([new Democratic($row['object_id'])->play_url()]);
            } elseif ($type !== null) {
                $playlist->add([['object_type' => $type, 'object_id' => $row['object_id']]]);
            }
        }

        $this->streamPlaylist($playlist, $streamType);

        return null;
    }
}
